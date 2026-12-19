## Nginx Push Stream

Use the `nginx-pushstream` skill for browser notifications, live progress updates, broadcasts, and WebSocket delivery.
Import package classes from `Cosmira\NginxPushstream`.

- For new Laravel notifications, implement `ShouldQueue` and use the `Illuminate\Bus\Queueable` trait.
  Call `notify()` to retry delivery independently of the original work.
  Use `notifyNow()` for HTTP transport tests or when a job already handles delivery retries.
  Include `php artisan queue:work` in setup instructions for asynchronous queues.
- For one user, return `[PushstreamChannel::class]` from `via()` and a `PushstreamMessage` from `toPushstream()`.
  Check `config('nginx-pushstream.channel_salt')` for default routes. Never substitute an application key.
  If the route is null, skip delivery and subscription. Keep the underlying operation running unless it requires delivery.
  For a completed result, queue the notification directly. Do not add a job just for delivery.
- For public events, use the `nginx-pushstream` driver and Laravel's public `Channel`.
- For an existing client payload, use `Publisher::sendJson()`. For serialized bytes, use `sendRaw()`.
- Set `NGINX_PUSHSTREAM_URL` to an internal HTTP publisher URL with exactly one `{channel}`.
  Authorize subscriptions in the application and nginx. The package has no Echo connector or private channels.
