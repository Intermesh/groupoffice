/**
 * Service worker of the web push module
 *
 * It shows the push messages of GroupOffice as notifications. The verification code of a new subscription is passed
 * to the open GroupOffice page, which saves it, because the service worker has no access token for the API.
 *
 * Closing or clicking a notification dismisses its alert in GroupOffice, with the token that came with the push message.
 * GroupOffice closes the notification when the alert is dismissed there.
 */

/**
 * Dismiss the alert of a notification on the server
 */
function dismissAlert(notification) {
	const data = notification.data || {};
	if (!data.id || !data.userId || !data.dismissToken) {
		// Pushed before the alerts had a token
		return Promise.resolve();
	}
	return fetch(new URL('api/page.php/community/webpush/dismiss', self.registration.scope), {
		method: 'POST',
		headers: {'Content-Type': 'application/json'},
		credentials: 'omit',
		body: JSON.stringify({alertId: data.id, userId: data.userId, token: data.dismissToken})
	}).catch(e => console.warn("Couldn't dismiss the alert", e));
}

self.addEventListener('notificationclose', event => {
	event.waitUntil(dismissAlert(event.notification));
});

self.addEventListener('install', () => {
	self.skipWaiting();
});

self.addEventListener('activate', event => {
	event.waitUntil(self.clients.claim());
});

self.addEventListener('push', event => {
	const data = event.data ? event.data.json() : {};

	if (data.verificationCode) {
		event.waitUntil(
			self.clients.matchAll({type: 'window', includeUncontrolled: true}).then(windows => {
				windows.forEach(w => w.postMessage({
					type: 'pushVerification',
					pushSubscriptionId: data.pushSubscriptionId,
					verificationCode: data.verificationCode
				}));
			})
		);
		return;
	}

	event.waitUntil(
		self.registration.showNotification(data.title || 'GroupOffice', {
			body: data.body || '',
			icon: data.icon || 'favicon.ico',
			// The same alert replaces its earlier notification
			tag: data.tag || (data.id ? 'alert-' + data.id : undefined),
			data
		})
	);
});

self.addEventListener('notificationclick', event => {
	// Doesn't fire "notificationclose", so dismiss it here, like a click on a notification in GroupOffice does
	event.notification.close();
	const url = (event.notification.data && event.notification.data.url) || self.registration.scope;

	event.waitUntil(Promise.all([
		dismissAlert(event.notification),
		self.clients.matchAll({type: 'window', includeUncontrolled: true}).then(windows => {
			const open = windows.find(w => w.url.startsWith(self.registration.scope));
			if (open) {
				return open.focus();
			}
			return self.clients.openWindow(url);
		})
	]));
});
