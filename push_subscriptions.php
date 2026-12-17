<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/push_notifications.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function pushRespond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function pushCurrentOwner(): ?array
{
    if (!empty($_SESSION['id_utilisateur'])) {
        return [
            'type' => 'user',
            'id' => (int)$_SESSION['id_utilisateur'],
            'branch_id' => (int)($_SESSION['succursale_id'] ?? 0) ?: null,
        ];
    }
    if (!empty($_SESSION['id_client'])) {
        return [
            'type' => 'client',
            'id' => (int)$_SESSION['id_client'],
            'branch_id' => (int)($_SESSION['succursale_vente'] ?? 0) ?: null,
        ];
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'config') {
    $owner = pushCurrentOwner();
    if (!$owner) {
        pushRespond(401, ['error' => 'Connectez-vous pour configurer les notifications.']);
    }

    $configuration = pushConfiguration();
    $enabled = pushIsConfigured();
    $subscribed = false;
    if ($enabled) {
        pushEnsureTables($pdo);
        $stmt = $pdo->prepare('SELECT 1 FROM push_subscriptions WHERE owner_type = ? AND owner_id = ? LIMIT 1');
        $stmt->execute([$owner['type'], $owner['id']]);
        $subscribed = (bool)$stmt->fetchColumn();
    }

    if (empty($_SESSION['csrf_push'])) {
        $_SESSION['csrf_push'] = bin2hex(random_bytes(32));
    }
    pushRespond(200, [
        'enabled' => $enabled,
        'publicKey' => $enabled ? $configuration['publicKey'] : '',
        'subscribed' => $subscribed,
        'csrfToken' => $_SESSION['csrf_push'],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: GET, POST');
    pushRespond(405, ['error' => 'Méthode non autorisée.']);
}

$owner = pushCurrentOwner();
if (!$owner) {
    pushRespond(401, ['error' => 'Connectez-vous pour gérer les notifications.']);
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $originHost = parse_url($origin, PHP_URL_HOST);
    $requestHost = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '');
    if (!$originHost || strcasecmp($originHost, $requestHost) !== 0) {
        pushRespond(403, ['error' => 'Origine de requête invalide.']);
    }
}

$request = json_decode(file_get_contents('php://input') ?: '', true);
$csrfToken = (string)($_SESSION['csrf_push'] ?? '');
if (!is_array($request) || $csrfToken === '' || !hash_equals($csrfToken, (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    pushRespond(403, ['error' => 'Jeton de sécurité invalide. Rechargez la page.']);
}

$action = $request['action'] ?? '';
if (!in_array($action, ['subscribe', 'unsubscribe', 'test'], true)) {
    pushRespond(400, ['error' => 'Action de notification inconnue.']);
}
if (!pushIsConfigured()) {
    pushRespond(503, ['error' => 'Les notifications Web Push ne sont pas configurées sur le serveur.']);
}

pushEnsureTables($pdo);

if ($action === 'subscribe') {
    $subscription = $request['subscription'] ?? null;
    $keys = is_array($subscription) ? ($subscription['keys'] ?? null) : null;
    $endpoint = is_array($subscription) && is_string($subscription['endpoint'] ?? null)
        ? $subscription['endpoint']
        : '';
    $p256dh = is_array($keys) && is_string($keys['p256dh'] ?? null) ? $keys['p256dh'] : '';
    $authToken = is_array($keys) && is_string($keys['auth'] ?? null) ? $keys['auth'] : '';
    $parsedEndpoint = parse_url($endpoint);
    $allowedHosts = [
        'fcm.googleapis.com',
        'updates.push.services.mozilla.com',
        'push.services.mozilla.com',
        'web.push.apple.com',
        'notify.windows.com',
    ];
    $host = strtolower((string)($parsedEndpoint['host'] ?? ''));
    $hostAllowed = in_array($host, $allowedHosts, true)
        || str_ends_with($host, '.push.services.mozilla.com');
    if (
        ($parsedEndpoint['scheme'] ?? '') !== 'https'
        || !$hostAllowed
        || (isset($parsedEndpoint['port']) && (int)$parsedEndpoint['port'] !== 443)
        || isset($parsedEndpoint['user'])
        || isset($parsedEndpoint['pass'])
        || !filter_var($endpoint, FILTER_VALIDATE_URL)
        || strlen($endpoint) > 2048
        || !preg_match('/^[A-Za-z0-9+/_=-]{40,200}$/', $p256dh)
        || !preg_match('/^[A-Za-z0-9+/_=-]{16,100}$/', $authToken)
    ) {
        pushRespond(400, ['error' => 'Abonnement de notification invalide.']);
    }

    $endpointHash = hash('sha256', $endpoint);
    $stmt = $pdo->prepare("
        INSERT INTO push_subscriptions
            (endpoint_hash, endpoint, p256dh, auth_token, owner_type, owner_id, branch_id)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            endpoint = VALUES(endpoint),
            p256dh = VALUES(p256dh),
            auth_token = VALUES(auth_token),
            owner_type = VALUES(owner_type),
            owner_id = VALUES(owner_id),
            branch_id = VALUES(branch_id),
            updated_at = CURRENT_TIMESTAMP
    ");
    $stmt->execute([
        $endpointHash,
        $endpoint,
        $p256dh,
        $authToken,
        $owner['type'],
        $owner['id'],
        $owner['branch_id'],
    ]);
    pushRespond(200, ['ok' => true, 'message' => 'Notifications activées sur cet appareil.']);
}

if ($action === 'unsubscribe') {
    $endpoint = is_string($request['endpoint'] ?? null) ? $request['endpoint'] : '';
    if ($endpoint === '' || strlen($endpoint) > 2048) {
        pushRespond(400, ['error' => 'Abonnement invalide.']);
    }
    $stmt = $pdo->prepare("
        DELETE FROM push_subscriptions
        WHERE endpoint_hash = ? AND owner_type = ? AND owner_id = ?
    ");
    $stmt->execute([hash('sha256', $endpoint), $owner['type'], $owner['id']]);
    pushRespond(200, ['ok' => true, 'message' => 'Notifications désactivées sur cet appareil.']);
}

$payload = [
    'title' => 'Test de notification',
    'body' => 'Les notifications de cette application sont prêtes sur cet appareil.',
    'url' => $owner['type'] === 'client' ? 'mes_commandes.php' : 'dashboard.php',
    'tag' => 'test-notification',
];
$result = pushDispatchOwners($pdo, [['type' => $owner['type'], 'id' => $owner['id']]], $payload);
if ($result['sent'] === 0) {
    pushRespond(502, ['error' => 'Le serveur n’a pas pu transmettre la notification de test. Vérifiez les journaux du serveur.']);
}
pushRespond(200, ['ok' => true, 'message' => 'Notification de test envoyée.']);
