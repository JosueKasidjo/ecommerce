<?php
require_once __DIR__ . '/config.php';

// Récupérer l'ID du produit
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    header('Location: index.php');
    exit;
}

// Récupérer le produit
$stmt = $pdo->prepare("
    SELECT p.*, c.nom_categorie
    FROM produits p
    LEFT JOIN categories c ON c.id = p.categorie_id
    WHERE p.id = ? AND p.statut = 'Disponible'
    LIMIT 1
");
$stmt->execute([$id]);
$produit = $stmt->fetch();

if (!$produit) {
    http_response_code(404);
    $titrePage = "Produit introuvable";
    ?>
    <!DOCTYPE html>
    <html lang="fr"><head><meta charset="UTF-8"><title>Produit introuvable</title><script src="https://cdn.tailwindcss.com"></script></head>
    <body class="min-h-screen bg-slate-50 flex items-center justify-center">
        <div class="text-center">
            <h1 class="text-4xl font-bold text-slate-800">Produit introuvable</h1>
            <p class="mt-2 text-slate-500">Ce produit n'existe pas ou n'est plus disponible.</p>
            <a href="index.php" class="mt-6 inline-block rounded-xl bg-green-700 px-6 py-3 text-sm font-bold text-white hover:bg-green-800">Retour à la boutique</a>
        </div>
        <?php include __DIR__ . '/_notifications.php'; ?>
    </body></html>
    <?php
    exit;
}

// Stock disponible (général + par succursale)
$stockGeneral = (int)$pdo->query("SELECT COALESCE(quantite,0) FROM stocks WHERE produit_id = " . (int)$id)->fetchColumn();

$stocksSucc = $pdo->prepare("
    SELECT s.nom, s.code, s.ville, COALESCE(ss.quantite,0) AS quantite
    FROM succursales s
    LEFT JOIN stocks_succursales ss ON ss.succursale_id = s.id AND ss.produit_id = ?
    WHERE s.statut = 'Active'
    ORDER BY s.type = 'CENTRALE' DESC, s.nom
");
$stocksSucc->execute([$id]);
$pointsDeVente = $stocksSucc->fetchAll();

// Produits similaires (même catégorie)
$similaires = [];
if ($produit['categorie_id']) {
    $stmtSim = $pdo->prepare("
        SELECT id, nom_produit, prix_vente, photo
        FROM produits
        WHERE categorie_id = ? AND id != ? AND statut = 'Disponible'
        ORDER BY date_creation DESC
        LIMIT 4
    ");
    $stmtSim->execute([$produit['categorie_id'], $id]);
    $similaires = $stmtSim->fetchAll();
}

$nomEntreprise = parametre('nom_entreprise', 'NEXIA');
$devise = parametre('devise', 'USD');

// Message éventuel (ajout au panier)
$message = $_GET['msg'] ?? '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($produit['nom_produit']) ?> | <?= h($nomEntreprise) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">

<header class="bg-white border-b border-slate-200 sticky top-0 z-20">
    <div class="max-w-6xl mx-auto px-4 py-4 flex items-center justify-between">
        <a href="index.php" class="text-2xl font-extrabold text-green-700"><?= h($nomEntreprise) ?></a>
        <div class="flex items-center gap-4 text-sm">
            <a href="index.php" class="text-slate-600 hover:text-green-700 font-semibold">Boutique</a>
            <a href="panier.php" class="rounded-xl bg-green-700 px-4 py-2 text-white font-semibold hover:bg-green-800">Mon panier</a>
        </div>
    </div>
</header>

<main class="max-w-6xl mx-auto px-4 py-10">

    <?php if ($message === 'ajoute'): ?>
        <div class="mb-6 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700">
            Produit ajouté au panier. <a href="panier.php" class="font-bold underline">Voir le panier</a>
        </div>
    <?php endif; ?>

    <!-- Fil d'ariane -->
    <nav class="mb-6 text-xs text-slate-500">
        <a href="index.php" class="hover:text-green-700">Accueil</a>
        <?php if ($produit['nom_categorie']): ?>
            <span> / </span>
            <span><?= h($produit['nom_categorie']) ?></span>
        <?php endif; ?>
        <span> / </span>
        <span class="font-semibold text-slate-700"><?= h($produit['nom_produit']) ?></span>
    </nav>

    <div class="grid grid-cols-1 gap-8 lg:grid-cols-2">

        <!-- Image -->
        <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <div class="aspect-square w-full overflow-hidden rounded-xl bg-slate-100">
                <?php if (!empty($produit['photo'])): ?>
                    <img src="<?= h($produit['photo']) ?>" alt="<?= h($produit['nom_produit']) ?>" class="h-full w-full object-cover">
                <?php else: ?>
                    <div class="flex h-full w-full items-center justify-center text-slate-400">Sans image</div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Infos -->
        <div>
            <h1 class="text-3xl font-extrabold text-slate-900"><?= h($produit['nom_produit']) ?></h1>

            <p class="mt-3 text-3xl font-extrabold text-green-700">
                <?= number_format((float)$produit['prix_vente'], 2, ',', ' ') ?> <?= h($devise) ?>
            </p>

            <?php if ($stockGeneral > 0): ?>
                <p class="mt-3 inline-block rounded-full bg-green-50 px-3 py-1 text-sm font-semibold text-green-700">
                    ✓ En stock (<?= $stockGeneral ?> disponibles en centrale)
                </p>
            <?php else: ?>
                <p class="mt-3 inline-block rounded-full bg-red-50 px-3 py-1 text-sm font-semibold text-red-700">
                    ✗ Rupture en centrale
                </p>
            <?php endif; ?>

            <?php if (!empty($produit['description'])): ?>
                <div class="mt-6">
                    <h2 class="text-sm font-bold uppercase tracking-wide text-slate-500 mb-2">Description</h2>
                    <p class="text-slate-700 leading-7"><?= nl2br(h($produit['description'])) ?></p>
                </div>
            <?php endif; ?>

            <!-- Ajout au panier -->
            <?php if ($stockGeneral > 0): ?>
                <form method="POST" action="panier.php" class="mt-8 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <input type="hidden" name="action" value="ajouter">
                    <input type="hidden" name="produit_id" value="<?= (int)$produit['id'] ?>">
                    <div>
                        <label class="mb-1 block text-sm font-semibold">Quantité</label>
                        <input type="number" name="quantite" value="1" min="1" max="<?= $stockGeneral ?>"
                               class="w-24 rounded-xl border border-slate-300 px-3 py-3 text-sm focus:border-green-500 outline-none">
                    </div>
                    <button type="submit" class="rounded-xl bg-green-700 px-6 py-3 text-sm font-bold text-white hover:bg-green-800">
                        Ajouter au panier
                    </button>
                </form>
            <?php endif; ?>

            <!-- Disponibilité par point de vente -->
            <div class="mt-8 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="text-sm font-bold uppercase tracking-wide text-slate-500 mb-3">Disponibilité en point de vente</h2>
                <ul class="space-y-2">
                    <?php foreach ($pointsDeVente as $pdv): ?>
                        <li class="flex items-center justify-between text-sm">
                            <span>
                                <span class="font-semibold text-slate-800"><?= h($pdv['nom']) ?></span>
                                <?php if ($pdv['ville']): ?><span class="text-xs text-slate-400"> — <?= h($pdv['ville']) ?></span><?php endif; ?>
                            </span>
                            <?php if ((int)$pdv['quantite'] > 0): ?>
                                <span class="rounded-full bg-green-50 px-2.5 py-1 text-xs font-semibold text-green-700"><?= (int)$pdv['quantite'] ?> dispo</span>
                            <?php else: ?>
                                <span class="text-xs text-slate-400">—</span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </div>

    <!-- Produits similaires -->
    <?php if (!empty($similaires)): ?>
        <section class="mt-12">
            <h2 class="text-xl font-bold text-slate-900 mb-4">Produits similaires</h2>
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                <?php foreach ($similaires as $s): ?>
                    <a href="produit.php?id=<?= (int)$s['id'] ?>" class="group rounded-2xl border border-slate-200 bg-white overflow-hidden shadow-sm transition hover:-translate-y-1 hover:shadow-md">
                        <div class="aspect-square overflow-hidden bg-slate-100">
                            <?php if (!empty($s['photo'])): ?>
                                <img src="<?= h($s['photo']) ?>" alt="<?= h($s['nom_produit']) ?>" class="h-full w-full object-cover">
                            <?php else: ?>
                                <div class="flex h-full w-full items-center justify-center text-slate-400 text-xs">Sans image</div>
                            <?php endif; ?>
                        </div>
                        <div class="p-3">
                            <p class="text-sm font-semibold text-slate-800 truncate"><?= h($s['nom_produit']) ?></p>
                            <p class="mt-1 text-sm font-bold text-green-700"><?= number_format((float)$s['prix_vente'], 2, ',', ' ') ?> <?= h($devise) ?></p>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

</main>

<footer class="mt-12 bg-green-950 text-green-100 py-6 text-center text-xs">
    © <?= date('Y') ?> <?= h($nomEntreprise) ?> — Tous droits réservés.
</footer>

<?php include __DIR__ . '/_notifications.php'; ?>
</body>
</html>