---
name: nginx-pushstream
description: Send Laravel notifications and events with cosmira/nginx-pushstream-broadcaster, preserve existing payloads, and diagnose missing nginx Push Stream WebSocket messages.
---

# Nginx Push Stream

## Notify one user

Use this pattern with version 2.1 or later. Laravel discovers the provider.
Set the internal publisher URL in the application environment. Include exactly one `{channel}`.

```dotenv
NGINX_PUSHSTREAM_URL=http://nginx/pub?id={channel}
```

Check the application's `config/nginx-pushstream.php` first. The package reads `NGINX_PUSHSTREAM_CHANNEL_SALT`
by default. Use the existing shared server-side secret. Never invent a fallback or reuse an application signing key.
Check only whether the configured value is present. Never print the secret.
Use Laravel's `Notifiable` trait on the authenticated user model.
The notification channel works without a broadcast connection.
Implement `ShouldQueue` and use `Queueable` on new notifications.
Call `notify()` for normal delivery. Run `php artisan queue:work` for an asynchronous queue connection.
The `sync` connection sends immediately.

```php
namespace App\Notifications;

use Cosmira\NginxPushstream\PushstreamChannel;
use Cosmira\NginxPushstream\PushstreamMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ReportReady extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $reportId) {}

    public function via(object $notifiable): array
    {
        return [PushstreamChannel::class];
    }

    public function toPushstream(object $notifiable): PushstreamMessage
    {
        return new PushstreamMessage(data: ['report_id' => $this->reportId], module: 'reports');
    }
}
```

```php
$user->notify(new \App\Notifications\ReportReady(42));
```

Check the closest notification and client handler first. Preserve the module name, field types, and metadata.
The channel adds the destination to the message.
For failures, call `->error('report_generation_failed')` on the message. Keep exception text out of the payload.
For legacy notifications, preserve `toArray()` if the client needs its original fields.
Adding `toPushstream()` overrides `toArray()`, even if the new method returns an invalid value.

## Resolve the subscriber channel

```php
use Cosmira\NginxPushstream\PushstreamChannel;

$channel = app(PushstreamChannel::class)->route($request->user());
```

Return the resolved name only to the authorized recipient. Keep the salt on the server.
If the channel is null, stop before constructing the WebSocket URL. Never subscribe to the string `"null"`.
Restrict the publisher to trusted hosts. Enforce subscriber access in nginx and the application.
Use a WebSocket client that understands the nginx message template. Echo.private is unsupported.

If the route is null, delivery stops before formatting. Skip only the notification unless the application
explicitly requires delivery for the operation. Check the following in order.

1. If the model defines `routeNotificationForPushstream()`, its result replaces personal routing.
   Pass the notification as the second argument to `route()` if the hook needs it.
2. Otherwise, check that the recipient implements `Authenticatable` and has a nonempty string or integer auth ID.
3. Check `config('nginx-pushstream.channel_salt')` for a nonempty string. Check that the ID fits the channel name rules.

To queue delivery without reloading the user, resolve the route before dispatch.
Queue the notification directly. Do not create a job just to call `notify()`.

```php
use Cosmira\NginxPushstream\PushstreamChannel;
use Illuminate\Support\Facades\Notification;

$notification = new \App\Notifications\ReportReady(42);
$channel = app(PushstreamChannel::class)->route($user, $notification);

if ($channel !== null) {
    Notification::route('pushstream', $channel)->notify($notification);
}
```

Only if a job already performs the operation, store the route with that job. Call `notify()` with the completed result.
Store the result in the notification so a delivery retry cannot repeat the operation.
Use `notifyNow()` when the current job already owns delivery retries or a synchronous fallback is required.

```php
use Illuminate\Support\Facades\Notification;

Notification::route('pushstream', $this->channel)->notifyNow(new \App\Notifications\ReportReady(42));
```

## Publish a public Laravel event

Add this entry to `connections` in `config/broadcasting.php`.
Set `BROADCAST_CONNECTION=nginx-pushstream` only if this should be the default connection.

```php
'nginx-pushstream' => ['driver' => 'nginx-pushstream'],
```

Implement `Illuminate\Contracts\Broadcasting\ShouldBroadcast` for queued delivery.
Use `Illuminate\Contracts\Broadcasting\ShouldBroadcastNow` for immediate delivery.
Return `new \Illuminate\Broadcasting\Channel('reports')` from `broadcastOn()`.
Use `broadcastAs()` for the event name and `broadcastWith()` for the data.
The driver sends `event` and `data` to every subscriber. It cannot exclude the sender with `toOthers()`.
Private and presence channels fail. Never move private data to a public channel to bypass this limit.

For a Laravel Broadcast Notification, return `['broadcast']` from `via()`.
Return an explicit public `Channel` from `broadcastOn()`. The default private channel fails.
Use `toBroadcast()` for the data. Send once for a shared audience. Sending once per user duplicates the broadcast.

## Match an existing wire format

Inject `Cosmira\NginxPushstream\Publisher` as `$publisher`. Choose one method by the body the client expects.

- `$publisher->sendJson($channel, $payload)` encodes the value without extra fields.
- `$publisher->sendRaw($channel, $bytes)` preserves serialized content.
  Passing JSON text to `sendJson()` encodes it twice.
- `$publisher->send($channel, $data)` adds the `channel_name` and `data` envelope.

Use ASCII letters, digits, underscores or hyphens. Dots and colons can follow the first character.
Avoid the reserved name `ALL`. Pass the unencoded name. The publisher encodes it for the URL.

## Verify delivery

Call `notifyNow()` in transport tests, even for queued notifications. This runs the channel in the test process.
Use a recipient whose `routeNotificationForPushstream()` returns null to test disabled delivery.

```php
use Illuminate\Support\Facades\Http;

Http::fake();

$user->notifyNow(new \App\Notifications\ReportReady(42));

Http::assertNothingSent();
```

For an enabled recipient, use `Http::assertSent()` to check the exact POST URL and body.
`Notification::fake()` skips the transport. In production, check the queue worker for queued delivery.
A retry can duplicate a POST, especially after partial delivery to multiple channels.
