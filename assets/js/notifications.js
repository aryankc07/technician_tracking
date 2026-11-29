(() => {
    'use strict';

    const center = document.getElementById('notification-center');
    const list = document.getElementById('notification-list');
    const badge = document.getElementById('notification-unread-count');
    const markAllButton = document.getElementById('notification-mark-all');
    if (!center || !list || !badge || !markAllButton) {
        return;
    }

    const endpoint = center.dataset.notificationsUrl;
    const csrfToken = center.dataset.csrfToken;
    let refreshTimer;

    function showMessage(message, isError = false) {
        list.replaceChildren();
        const paragraph = document.createElement('p');
        paragraph.className = `small p-3 mb-0${isError ? ' text-danger' : ' text-muted'}`;
        paragraph.setAttribute('role', isError ? 'alert' : 'status');
        paragraph.textContent = message;
        list.append(paragraph);
    }

    async function request(method, payload) {
        const options = {
            method,
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        };
        if (method === 'POST') {
            options.headers['Content-Type'] = 'application/json';
            options.headers['X-CSRF-Token'] = csrfToken;
            options.body = JSON.stringify(payload);
        }

        const response = await fetch(endpoint, options);
        let result;
        try {
            result = await response.json();
        } catch {
            throw new Error('The notification service returned an invalid response.');
        }
        if (!response.ok) {
            throw new Error(typeof result.error === 'string' ? result.error : 'The notification request failed.');
        }
        return result;
    }

    function formatDate(value) {
        const date = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString();
    }

    async function markAsRead(notification) {
        await request('POST', { action: 'mark_read', id: notification.id });
        if (notification.link) {
            window.location.assign(notification.link);
        } else {
            await refresh();
        }
    }

    function renderNotification(notification) {
        const item = notification.link
            ? document.createElement('a')
            : document.createElement('button');
        item.className = `notification-item${notification.is_read ? '' : ' is-unread'}`;
        if (notification.link) {
            item.href = notification.link;
        } else {
            item.type = 'button';
        }

        const title = document.createElement('strong');
        title.className = 'd-block';
        title.textContent = notification.title;
        const message = document.createElement('span');
        message.className = 'd-block small';
        message.textContent = notification.message;
        const date = document.createElement('span');
        date.className = 'd-block notification-date';
        date.textContent = formatDate(notification.created_at);
        item.append(title, message, date);

        if (!notification.is_read) {
            item.addEventListener('click', async (event) => {
                if (notification.link) {
                    event.preventDefault();
                }
                try {
                    await markAsRead(notification);
                } catch (error) {
                    showMessage(error.message || 'This notification could not be marked as read.', true);
                }
            });
        }
        return item;
    }

    function render(result) {
        if (!Array.isArray(result.notifications) || !Number.isInteger(result.unread_count)) {
            throw new Error('The notification service returned unexpected data.');
        }

        const unreadCount = Math.max(0, result.unread_count);
        badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
        badge.hidden = unreadCount === 0;
        badge.setAttribute('aria-label', `${unreadCount} unread notifications`);
        markAllButton.disabled = unreadCount === 0;
        list.replaceChildren();

        if (result.notifications.length === 0) {
            showMessage('You are all caught up.');
            return;
        }
        result.notifications.forEach((notification) => list.append(renderNotification(notification)));
    }

    async function refresh() {
        try {
            render(await request('GET'));
        } catch (error) {
            showMessage(error.message || 'Notifications could not be loaded.', true);
        }
    }

    markAllButton.addEventListener('click', async () => {
        markAllButton.disabled = true;
        try {
            await request('POST', { action: 'mark_all_read' });
            await refresh();
        } catch (error) {
            markAllButton.disabled = false;
            showMessage(error.message || 'Notifications could not be marked as read.', true);
        }
    });

    refresh();
    refreshTimer = window.setInterval(refresh, 60000);
    window.addEventListener('pagehide', () => window.clearInterval(refreshTimer), { once: true });
})();
