<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../includes/functions.php';

$userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($userId === false) {
    api_json_response(['error' => 'Sign in to view notifications.'], 401);
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    api_json_response(['error' => 'Use GET to list notifications or POST to mark them as read.'], 405);
}

try {
    require_once __DIR__ . '/../config/database.php';
    $accountStatement = $pdo->prepare(
        'SELECT role, status FROM users WHERE id = :user_id LIMIT 1'
    );
    $accountStatement->execute(['user_id' => $userId]);
    $account = $accountStatement->fetch();
    if (!$account
        || !in_array($account['role'], ['admin', 'customer', 'technician'], true)
        || $account['role'] !== ($_SESSION['role'] ?? null)) {
        api_json_response(['error' => 'This account cannot access notifications.'], 403);
    }
    if ($account['status'] !== 'active') {
        api_json_response(['error' => 'This account is not active.'], 403);
    }

    if ($method === 'POST') {
        $csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (!verify_csrf_token(is_string($csrfHeader) ? $csrfHeader : null)) {
            api_json_response(['error' => 'Your session token is invalid. Reload the page and try again.'], 419);
        }

        try {
            $rawPayload = file_get_contents('php://input');
            if (!is_string($rawPayload)) {
                api_json_response(['error' => 'The notification action could not be read.'], 400);
            }
            $payload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            api_json_response(['error' => 'Send a valid JSON notification action.'], 400);
        }

        if (!is_array($payload) || !is_string($payload['action'] ?? null)) {
            api_json_response(['error' => 'Choose a valid notification action.'], 422);
        }

        if ($payload['action'] === 'mark_all_read') {
            $markAll = $pdo->prepare(
                'UPDATE notifications SET is_read = 1 WHERE user_id = :user_id AND is_read = 0'
            );
            $markAll->execute(['user_id' => $userId]);
        } elseif ($payload['action'] === 'mark_read') {
            $notificationValue = $payload['id'] ?? null;
            $notificationId = is_int($notificationValue) || is_string($notificationValue)
                ? filter_var($notificationValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($notificationId === false) {
                api_json_response(['error' => 'Choose a valid notification.'], 422);
            }

            $markRead = $pdo->prepare(
                'UPDATE notifications SET is_read = 1
                 WHERE id = :notification_id AND user_id = :user_id AND is_read = 0'
            );
            $markRead->execute([
                'notification_id' => $notificationId,
                'user_id' => $userId,
            ]);
            if ($markRead->rowCount() === 0) {
                $ownsNotification = $pdo->prepare(
                    'SELECT id FROM notifications WHERE id = :notification_id AND user_id = :user_id LIMIT 1'
                );
                $ownsNotification->execute([
                    'notification_id' => $notificationId,
                    'user_id' => $userId,
                ]);
                if (!$ownsNotification->fetch()) {
                    api_json_response(['error' => 'Notification not found.'], 404);
                }
            }
        } else {
            api_json_response(['error' => 'Choose a valid notification action.'], 422);
        }
    }

    $unreadStatement = $pdo->prepare(
        'SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0'
    );
    $unreadStatement->execute(['user_id' => $userId]);
    $unreadCount = (int) $unreadStatement->fetchColumn();

    if ($method === 'POST') {
        api_json_response(['ok' => true, 'unread_count' => $unreadCount]);
    }

    $notificationsStatement = $pdo->prepare(
        'SELECT id, title, message, link, is_read, created_at
         FROM notifications
         WHERE user_id = :user_id
         ORDER BY created_at DESC, id DESC
         LIMIT 10'
    );
    $notificationsStatement->execute(['user_id' => $userId]);
    $notifications = [];
    foreach ($notificationsStatement->fetchAll() as $notification) {
        $notifications[] = [
            'id' => (int) $notification['id'],
            'title' => (string) $notification['title'],
            'message' => (string) $notification['message'],
            'link' => notification_url(
                $notification['link'] === null ? null : (string) $notification['link']
            ),
            'is_read' => (bool) $notification['is_read'],
            'created_at' => (string) $notification['created_at'],
        ];
    }

    api_json_response([
        'unread_count' => $unreadCount,
        'notifications' => $notifications,
    ]);
} catch (PDOException $exception) {
    error_log('Notification request failed: ' . $exception->getMessage());
    api_json_response(['error' => 'Notifications are unavailable right now.'], 500);
}
