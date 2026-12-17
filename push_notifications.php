<?php

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

function pushConfiguration(): array
{
    $path = __DIR__ . '/push_config.php';
    if (!is_file($path)) {
        return ['publicKey' => '', 'privateKey' => '', 'subject' => ''];
    }

    $configuration = require $path;
    if (!is_array($configuration)) {
        throw new RuntimeException('Le fichier push_config.php doit retourner un tableau.');
    }

    return [
        'publicKey' => trim((string)($configuration['publicKey'] ?? '')),
        'privateKey' => trim((string)($configuration['privateKey'] ?? '')),
        'subject' => trim((string)($configuration['subject'] ?? '')),
    ];
}

function pushIsConfigured(): bool
{
    $configuration = pushConfiguration();
    return $configuration['publicKey'] !== ''
        && $configuration['privateKey'] !== ''
        && preg_match('/^(mailto:.+|https:\/\/.+)$/', $configuration['subject']) === 1
        && is_file(__DIR__ . '/vendor/autoload.php');
}

function pushRunSafely(callable $action, string $context): void
{
    try {
        $action();
    } catch (Throwable $e) {
        error_log('Notification non transmise (' . $context . ') : ' . $e->getMessage());
    }
}

function pushEnsureTables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS push_subscriptions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            endpoint_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            endpoint TEXT NOT NULL,
            p256dh VARCHAR(255) NOT NULL,
            auth_token VARCHAR(255) NOT NULL,
            owner_type ENUM('user','client') NOT NULL,
            owner_id INT NOT NULL,
            branch_id INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_push_endpoint_hash (endpoint_hash),
            KEY idx_push_owner (owner_type, owner_id),
            KEY idx_push_branch (branch_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS push_stock_alerts (
            scope_key VARCHAR(32) NOT NULL,
            product_id INT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (scope_key, product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function pushDispatchOwners(PDO $pdo, array $owners, array $payload): array
{
    $ownersUniques = [];
    foreach ($owners as $owner) {
        $type = $owner['type'] ?? '';
        $id = (int)($owner['id'] ?? 0);
        if (in_array($type, ['user', 'client'], true) && $id > 0) {
            $ownersUniques[$type . ':' . $id] = ['type' => $type, 'id' => $id];
        }
    }
    if ($ownersUniques === []) {
        return ['sent' => 0, 'failed' => 0];
    }

    pushEnsureTables($pdo);
    $conditions = [];
    $parameters = [];
    foreach ($ownersUniques as $owner) {
        $conditions[] = '(owner_type = ? AND owner_id = ?)';
        $parameters[] = $owner['type'];
        $parameters[] = $owner['id'];
    }

    $stmt = $pdo->prepare(
        'SELECT endpoint_hash, endpoint, p256dh, auth_token
         FROM push_subscriptions WHERE ' . implode(' OR ', $conditions)
    );
    $stmt->execute($parameters);
    $subscriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($subscriptions === []) {
        return ['sent' => 0, 'failed' => 0];
    }

    if (!pushIsConfigured()) {
        error_log('Web Push non envoyé : dépendance ou configuration VAPID manquante.');
        return ['sent' => 0, 'failed' => count($subscriptions)];
    }

    try {
        require_once __DIR__ . '/vendor/autoload.php';
        $configuration = pushConfiguration();
        $webPush = new WebPush([
            'VAPID' => [
                'subject' => $configuration['subject'],
                'publicKey' => $configuration['publicKey'],
                'privateKey' => $configuration['privateKey'],
            ],
        ]);
        $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encodedPayload === false) {
            throw new RuntimeException('Impossible d’encoder la notification Web Push.');
        }

        foreach ($subscriptions as $row) {
            $webPush->queueNotification(
                Subscription::create([
                    'endpoint' => $row['endpoint'],
                    'keys' => ['p256dh' => $row['p256dh'], 'auth' => $row['auth_token']],
                ]),
                $encodedPayload,
                ['TTL' => 86400, 'urgency' => 'normal']
            );
        }

        $resultats = ['sent' => 0, 'failed' => 0];
        $delete = $pdo->prepare('DELETE FROM push_subscriptions WHERE endpoint_hash = ?');
        foreach ($webPush->flush() as $report) {
            $endpoint = $report->getEndpoint();
            if ($report->isSuccess()) {
                $resultats['sent']++;
            } else {
                $resultats['failed']++;
                error_log('Échec Web Push ' . hash('sha256', $endpoint) . ': ' . $report->getReason());
                if ($report->isSubscriptionExpired()) {
                    $delete->execute([hash('sha256', $endpoint)]);
                }
            }
        }

        return $resultats;
    } catch (Throwable $e) {
        error_log('Erreur Web Push : ' . $e->getMessage());
        return ['sent' => 0, 'failed' => count($subscriptions)];
    }
}

function pushNotifyClient(PDO $pdo, int $clientId, string $title, string $body, string $url, string $tag): array
{
    return pushDispatchOwners($pdo, [['type' => 'client', 'id' => $clientId]], [
        'title' => $title,
        'body' => $body,
        'url' => $url,
        'tag' => $tag,
    ]);
}

function pushNotifyBranch(PDO $pdo, ?int $branchId, string $title, string $body, string $url, string $tag): array
{
    $sql = "
        SELECT id FROM utilisateurs
        WHERE statut = 'Actif'
          AND (
              role IN ('Administrateur', 'Gestionnaire')
              OR (role IN ('Caissier', 'Vendeur') AND succursale_id = ?)
          )
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$branchId]);
    $owners = array_map(
        static fn(array $row): array => ['type' => 'user', 'id' => (int)$row['id']],
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );

    return pushDispatchOwners($pdo, $owners, [
        'title' => $title,
        'body' => $body,
        'url' => $url,
        'tag' => $tag,
    ]);
}

function pushCheckLowStock(PDO $pdo, int $productId, int $branchId): void
{
    $centralId = (int)($pdo->query("SELECT id FROM succursales WHERE type = 'CENTRALE' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
    $stockGeneral = $branchId === 0 || $branchId === $centralId;

    if ($stockGeneral) {
        $stmt = $pdo->prepare("
            SELECT p.nom_produit, COALESCE(s.quantite, 0) AS quantite,
                   COALESCE(s.seuil_alerte, 5) AS seuil
            FROM produits p
            LEFT JOIN stocks s ON s.produit_id = p.id
            WHERE p.id = ?
            LIMIT 1
        ");
        $scopeKey = 'general';
        $notificationBranchId = $centralId > 0 ? $centralId : null;
    } else {
        $stmt = $pdo->prepare("
            SELECT p.nom_produit, COALESCE(ss.quantite, 0) AS quantite,
                   COALESCE(ss.seuil_alerte, 5) AS seuil
            FROM produits p
            LEFT JOIN stocks_succursales ss
              ON ss.produit_id = p.id AND ss.succursale_id = ?
            WHERE p.id = ?
            LIMIT 1
        ");
        $scopeKey = 'branch-' . $branchId;
        $notificationBranchId = $branchId;
    }

    $stmt->execute($stockGeneral ? [$productId] : [$branchId, $productId]);
    $stock = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$stock) {
        return;
    }

    pushEnsureTables($pdo);
    if ((int)$stock['quantite'] <= (int)$stock['seuil']) {
        $mark = $pdo->prepare('INSERT IGNORE INTO push_stock_alerts (scope_key, product_id) VALUES (?, ?)');
        $mark->execute([$scopeKey, $productId]);
        if ($mark->rowCount() === 1) {
            $resultat = pushNotifyBranch(
                $pdo,
                $notificationBranchId,
                'Stock faible',
                $stock['nom_produit'] . ' : ' . (int)$stock['quantite'] . ' unité(s) restante(s).',
                'stock.php',
                'stock-faible-' . $scopeKey . '-' . $productId
            );
            if ($resultat['sent'] === 0 && $resultat['failed'] === 0) {
                $pdo->prepare('DELETE FROM push_stock_alerts WHERE scope_key = ? AND product_id = ?')
                    ->execute([$scopeKey, $productId]);
            }
        }
    } else {
        $pdo->prepare('DELETE FROM push_stock_alerts WHERE scope_key = ? AND product_id = ?')
            ->execute([$scopeKey, $productId]);
    }
}
