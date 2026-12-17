self.addEventListener('push', event => {
    let payload = {};

    try {
        payload = event.data ? event.data.json() : {};
    } catch (error) {
        payload = { body: event.data ? event.data.text() : '' };
    }

    const title = payload.title || 'E-Commerce';
    const icon = new URL('app-icon.svg', self.registration.scope).href;
    const options = {
        body: payload.body || 'Vous avez une nouvelle notification.',
        icon,
        badge: icon,
        tag: payload.tag || undefined,
        data: { url: payload.url || 'dashboard.php' },
        renotify: false
    };

    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', event => {
    event.notification.close();

    const destination = new URL(event.notification.data.url || 'dashboard.php', self.registration.scope);
    if (destination.origin !== self.location.origin) return;

    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const client of windows) {
            if (new URL(client.url).origin === self.location.origin) {
                await client.navigate(destination.href);
                return client.focus();
            }
        }

        return self.clients.openWindow(destination.href);
    })());
});
