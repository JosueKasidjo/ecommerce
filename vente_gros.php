<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/push_notifications.php';
if (!isset($_SESSION['id_utilisateur'])) { header('Location: login.php'); exit; }

$nomUtilisateur  = $_SESSION['nom'] ?? 'Administrateur';
$roleUtilisateur = $_SESSION['role'] ?? 'Administrateur';
$accesRestreint = utilisateurEstLimiteAuPointDeVente();
$succursaleUtilisateurId = $accesRestreint ? exigerSuccursaleUtilisateur() : 0;
$nomEntreprise   = parametre('nom_entreprise', 'NEXIA');
$tauxTVA         = (float)parametre('taux_tva', 0);

$erreur = ''; $message = ''; $avertissement = ''; $derniereCommandeId = 0;

// --- Succursales actives ---
$succursales = $pdo->query("SELECT id, nom, code, type FROM succursales WHERE statut='Active' ORDER BY type='CENTRALE' DESC, nom")->fetchAll();
if ($accesRestreint) {
    $succursales = array_values(array_filter(
        $succursales,
        static fn($succursale) => (int)$succursale['id'] === $succursaleUtilisateurId
    ));
}
$idsSuccursalesActives = array_map('intval', array_column($succursales, 'id'));
$succursaleDefaut = (int)parametre('succursale_par_defaut', 1);
if ($accesRestreint) {
    $succursaleDefaut = $succursaleUtilisateurId;
} elseif (!array_filter($succursales, fn($s) => (int)$s['id'] === $succursaleDefaut)) {
    $succursaleDefaut = (int)($succursales[0]['id'] ?? 0);
}
$succursaleCentraleId = 0;
foreach ($succursales as $succursale) {
    if (strtoupper((string)$succursale['type']) === 'CENTRALE') {
        $succursaleCentraleId = (int)$succursale['id'];
        break;
    }
}

// ============================================================
// TRAITEMENT DE LA VENTE EN GROS
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'vendre') {
    $succId     = (int)($_POST['succursale_id'] ?? 0);
    $clientNom  = trim($_POST['client_nom'] ?? '');
    $clientTel  = trim($_POST['client_telephone'] ?? '');
    $methode    = $_POST['methode_paiement'] ?? 'Especes';
    $remiseType = $_POST['remise_type'] ?? 'pourcentage'; // pourcentage | montant
    $remiseValeur = max(0, (float)($_POST['remise_valeur'] ?? 0));
    $panierJson = $_POST['panier_json'] ?? '[]';
    $panier     = json_decode($panierJson, true);

    if ($succId <= 0 || !in_array($succId, $idsSuccursalesActives, true)
        || ($accesRestreint && $succId !== $succursaleUtilisateurId)) {
        $erreur = "Veuillez choisir un point de vente.";
    } elseif (!is_array($panier) || empty($panier)) {
        $erreur = "Le panier est vide. Ajoutez au moins un produit.";
    } elseif ($clientNom === '') {
        $erreur = "Veuillez indiquer le nom du client.";
    } else {
        try {
            $pdo->beginTransaction();

            // 1) Récupérer ou créer le client
            $clientId = 0;
            if ($clientTel !== '') {
                $stmt = $pdo->prepare("SELECT id FROM clients WHERE telephone = ? LIMIT 1");
                $stmt->execute([$clientTel]);
                $clientId = (int)($stmt->fetchColumn() ?: 0);
            }
            if ($clientId === 0) {
                $parts = preg_split('/\s+/', $clientNom, 2);
                $prenom = $parts[0] ?? 'Client';
                $nom    = $parts[1] ?? 'Grossiste';
                $stmt = $pdo->prepare("
                    INSERT INTO clients (nom, postnom, prenom, telephone, email, adresse, date_creation)
                    VALUES (?, '', ?, ?, NULL, NULL, NOW())
                ");
                $stmt->execute([$nom, $prenom, $clientTel ?: '000000']);
                $clientId = (int)$pdo->lastInsertId();
            }

            // 2) Calcul du total + vérification du stock
            $totalBrut = 0;
            $lignesValides = [];
            foreach ($panier as $item) {
                $pid = (int)($item['produit_id'] ?? 0);
                $qte = max(1, (int)($item['quantite'] ?? 1));
                $prixPerso = (float)($item['prix'] ?? 0);
                if ($pid <= 0) continue;

                $stmt = $pdo->prepare("SELECT id, nom_produit, prix_vente FROM produits WHERE id = ? AND statut='Disponible'");
                $stmt->execute([$pid]);
                $prod = $stmt->fetch();
                if (!$prod) throw new RuntimeException("Produit introuvable ou inactif.");

                if ($succId === $succursaleCentraleId) {
                    $stmtS = $pdo->prepare("SELECT quantite FROM stocks WHERE produit_id = ? FOR UPDATE");
                    $stmtS->execute([$pid]);
                    $stockDispo = (int)($stmtS->fetchColumn() ?: 0);
                } else {
                    $stmtS = $pdo->prepare("SELECT quantite FROM stocks_succursales WHERE produit_id = ? AND succursale_id = ? FOR UPDATE");
                    $stmtS->execute([$pid, $succId]);
                    $stockDispo = (int)($stmtS->fetchColumn() ?: 0);
                }

                if ($stockDispo < $qte) {
                    throw new RuntimeException("Stock insuffisant pour « {$prod['nom_produit']} » (disponible : $stockDispo, demandé : $qte).");
                }

                // Prix : on prend le prix personnalisé s'il est > 0, sinon le prix normal
                $prix = $prixPerso > 0 ? $prixPerso : (float)$prod['prix_vente'];
                $sous  = $prix * $qte;
                $totalBrut += $sous;
                $lignesValides[] = [
                    'produit_id' => $pid,
                    'nom'        => $prod['nom_produit'],
                    'prix'       => $prix,
                    'quantite'   => $qte,
                    'sous_total' => $sous,
                ];
            }

            if (empty($lignesValides)) {
                throw new RuntimeException("Aucune ligne valide dans le panier.");
            }

            // 3) Appliquer la remise globale
            $montantRemise = 0;
            if ($remiseValeur > 0) {
                if ($remiseType === 'pourcentage') {
                    $remiseValeur = min(100, $remiseValeur);
                    $montantRemise = $totalBrut * $remiseValeur / 100;
                } else {
                    $montantRemise = min($totalBrut, $remiseValeur);
                }
            }
            $total = max(0, $totalBrut - $montantRemise);

            // 4) Créer la commande (VG = Vente en Gros, statut Livree)
            $numero = numeroDocument('VG');
            $pdo->prepare("
                INSERT INTO commandes (numero_commande, client_id, succursale_id, montant_total, statut, date_commande)
                VALUES (?, ?, ?, ?, 'Livree', NOW())
            ")->execute([$numero, $clientId, $succId, $total]);
            $commandeId = (int)$pdo->lastInsertId();

            // 5) Détails + décrément stock
            $stmtDetail = $pdo->prepare("
                INSERT INTO details_commande (commande_id, produit_id, quantite, prix_unitaire, sous_total)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmtDecrGen = $pdo->prepare("UPDATE stocks SET quantite = quantite - ?, derniere_modification = NOW() WHERE produit_id = ?");
            $stmtDecrSuc = $pdo->prepare("UPDATE stocks_succursales SET quantite = quantite - ?, date_maj = NOW() WHERE produit_id = ? AND succursale_id = ?");
            $stmtMvt     = $pdo->prepare("
                INSERT INTO mouvements_stock (produit_id, succursale_id, utilisateur_id, type_mouvement, quantite, motif)
                VALUES (?, ?, ?, 'Sortie', ?, ?)
            ");

            foreach ($lignesValides as $l) {
                $stmtDetail->execute([$commandeId, $l['produit_id'], $l['quantite'], $l['prix'], $l['sous_total']]);

                if ($succId === $succursaleCentraleId) {
                    $stmtDecrGen->execute([$l['quantite'], $l['produit_id']]);
                } else {
                    $stmtDecrSuc->execute([$l['quantite'], $l['produit_id'], $succId]);
                }

                $stmtMvt->execute([$l['produit_id'], $succId === $succursaleCentraleId ? null : $succId,
                                   $_SESSION['id_utilisateur'], $l['quantite'], "Vente en gros $numero"]);
            }

            // 6) Paiement
            $pdo->prepare("
                INSERT INTO paiements (commande_id, montant, mode_paiement, statut, date_paiement)
                VALUES (?, ?, ?, 'Valide', NOW())
            ")->execute([$commandeId, $total, $methode]);

            // 7) Caisse
            $stmtCaisse = $pdo->prepare("
                SELECT id FROM caisse_sessions
                WHERE succursale_id = ? AND statut = 'Ouverte'
                ORDER BY date_ouverture DESC LIMIT 1
                FOR UPDATE
            ");
            $stmtCaisse->execute([$succId]);
            $sessionCaisseId = (int)($stmtCaisse->fetchColumn() ?: 0);
            if ($sessionCaisseId > 0) {
                $pdo->prepare("
                    INSERT INTO caisse_mouvements (session_id, utilisateur_id, type, montant, libelle, reference)
                    VALUES (?, ?, 'Encaissement', ?, ?, ?)
                ")->execute([
                    $sessionCaisseId,
                    (int)$_SESSION['id_utilisateur'],
                    $total,
                    "Vente en gros $numero ($methode)" . ($montantRemise > 0 ? " — remise " . formatMontant($montantRemise) : ''),
                    $numero,
                ]);
            }

            $pdo->commit();

            pushRunSafely(static function () use ($pdo, $succId, $numero, $total, $lignesValides): void {
                pushNotifyBranch(
                    $pdo,
                    $succId,
                    'Nouvelle vente en gros',
                    'Vente ' . $numero . ' enregistrée pour ' . formatMontant($total) . '.',
                    'commandes.php',
                    'vente-gros-' . $numero
                );
                foreach ($lignesValides as $ligne) {
                    pushCheckLowStock($pdo, (int)$ligne['produit_id'], $succId);
                }
            }, 'vente en gros ' . $numero);

            $message = "Vente en gros $numero enregistrée (" . formatMontant($total) . ").";
            if ($montantRemise > 0) {
                $message .= " Remise appliquée : " . formatMontant($montantRemise) . ".";
            }
            if ($sessionCaisseId > 0) {
                $message .= " Montant affecté à la caisse.";
            } else {
                $avertissement = "Aucune caisse ouverte pour ce point de vente : le montant n'a pas été affecté à une caisse.";
            }
            $derniereCommandeId = $commandeId;

        } catch (Throwable $e) {
            $pdo->rollBack();
            $erreur = $e->getMessage();
        }
    }
}

// ============================================================
// DONNÉES POUR L'INTERFACE
// ============================================================
$stmtProduits = $pdo->prepare("
    SELECT p.id, p.nom_produit, p.photo, p.prix_vente
    FROM produits p
    WHERE p.statut = 'Disponible'
    ORDER BY p.id DESC
");
$stmtProduits->execute();
$produits = $stmtProduits->fetchAll();

// Stock par succursale pour le JS
$stockParSucc = [];
if ($accesRestreint) {
    $stmtStocks = $pdo->prepare("SELECT succursale_id, produit_id, quantite FROM stocks_succursales WHERE succursale_id = ?");
    $stmtStocks->execute([$succursaleUtilisateurId]);
    $rows = $stmtStocks->fetchAll();
} else {
    $rows = $pdo->query("SELECT succursale_id, produit_id, quantite FROM stocks_succursales")->fetchAll();
}
foreach ($rows as $r) {
    $stockParSucc[(int)$r['succursale_id']][(int)$r['produit_id']] = (int)$r['quantite'];
}
if (!$accesRestreint || $succursaleUtilisateurId === $succursaleCentraleId) {
    foreach ($pdo->query("SELECT produit_id, quantite FROM stocks")->fetchAll() as $r) {
        $stockParSucc[$succursaleCentraleId][(int)$r['produit_id']] = (int)$r['quantite'];
    }
}

// Ventes en gros récentes
$sqlVentesRecentes = "
    SELECT c.id, c.numero_commande, c.date_commande, c.montant_total,
           cl.nom, cl.postnom, cl.prenom,
           s.nom AS succursale_nom, s.code AS succursale_code,
           (SELECT COUNT(*) FROM details_commande dc WHERE dc.commande_id = c.id) AS nb_produits
    FROM commandes c
    INNER JOIN clients cl ON cl.id = c.client_id
    LEFT JOIN succursales s ON s.id = c.succursale_id
    WHERE c.statut = 'Livree' AND c.numero_commande LIKE 'VG-%'
    " . ($accesRestreint ? "AND c.succursale_id = ?" : "") . "
    ORDER BY c.date_commande DESC
    LIMIT 15
";
$stmtVentesRecentes = $pdo->prepare($sqlVentesRecentes);
$stmtVentesRecentes->execute($accesRestreint ? [$succursaleUtilisateurId] : []);
$ventesRecentes = $stmtVentesRecentes->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <link rel="stylesheet" href="scrollbar.css">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Vente en gros | <?= h($nomEntreprise) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
<div class="min-h-screen md:flex">

    <?php include __DIR__ . '/_aside.php'; ?>

    <main class="min-w-0 flex-1 md:ml-64">

        <header class="sticky top-0 z-20 flex items-center justify-between border-b border-slate-200 bg-white/95 px-5 py-4 backdrop-blur sm:px-8">
            <div>
                <p class="text-xs font-medium text-slate-400">Administration / Ventes</p>
                <h1 class="mt-1 text-xl font-extrabold text-slate-900 sm:text-2xl">Vente en gros</h1>
            </div>
            <div class="flex items-center gap-3">
                <div class="hidden text-right sm:block">
                    <p class="text-sm font-bold text-slate-800"><?= h($nomUtilisateur) ?></p>
                    <p class="text-xs text-green-600"><?= h($roleUtilisateur) ?></p>
                </div>
                <div class="flex h-10 w-10 items-center justify-center rounded-full bg-green-100 font-bold text-green-700"><?= h(strtoupper(substr($nomUtilisateur,0,1))) ?></div>
            </div>
        </header>

        <div class="p-5 sm:p-8">

            <?php if ($erreur !== ''): ?>
                <div class="mb-6 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"><?= h($erreur) ?></div>
            <?php endif; ?>
            <?php if ($avertissement !== ''): ?>
                <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800"><?= h($avertissement) ?></div>
            <?php endif; ?>
            <?php if ($message !== ''): ?>
                <div class="mb-6 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700 flex items-center justify-between">
                    <span><?= h($message) ?></span>
                    <?php if ($derniereCommandeId): ?>
                        <a href="facture.php?id=<?= (int)$derniereCommandeId ?>" target="_blank"
                           class="rounded-lg bg-green-700 px-3 py-2 text-xs font-bold text-white hover:bg-green-800">
                            Imprimer la facture
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">

                <!-- Colonne gauche : catalogue -->
                <section class="xl:col-span-2">
                    <div class="mb-4 rounded-2xl border border-slate-100 bg-white p-4 shadow-sm">
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-xs font-semibold text-slate-500">Point de vente</label>
                                <select id="selectSucc" onchange="onSuccursaleChange()" required
                                        class="w-full rounded-xl border border-slate-200 px-4 py-2.5 text-sm focus:border-green-500 outline-none">
                                    <?php foreach ($succursales as $s): ?>
                                        <option value="<?= (int)$s['id'] ?>" <?= $succursaleDefaut === (int)$s['id'] ? 'selected' : '' ?>>
                                            <?= h($s['nom']) ?> (<?= h($s['code']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-semibold text-slate-500">Rechercher un produit</label>
                                <input type="text" id="rechercheProduit" oninput="filtrerProduits()" placeholder="Nom du produit..."
                                       class="w-full rounded-xl border border-slate-200 px-4 py-2.5 text-sm focus:border-green-500 outline-none">
                            </div>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-slate-100 bg-white shadow-sm">
                        <div class="border-b border-slate-100 px-5 py-4">
                            <h3 class="font-bold text-slate-900">Catalogue — Vente en gros</h3>
                            <p class="mt-1 text-xs text-slate-400">Cliquez sur un produit pour l'ajouter au panier</p>
                        </div>
                        <div id="grilleProduits" class="grid grid-cols-1 gap-2 p-4 sm:grid-cols-2 lg:grid-cols-3 max-h-[500px] overflow-y-auto">
                            <?php if (empty($produits)): ?>
                                <p id="aucunProduitPoint" class="col-span-full py-10 text-center text-sm text-slate-400">Aucun produit disponible dans ce point de vente.</p>
                            <?php endif; ?>
                            <?php foreach ($produits as $p): ?>
                                <button type="button"
                                        data-id="<?= (int)$p['id'] ?>"
                                        data-nom="<?= h($p['nom_produit']) ?>"
                                        data-prix="<?= (float)$p['prix_vente'] ?>"
                                        onclick="ajouterAuPanier(this)"
                                        class="group flex min-h-20 items-center gap-3 rounded-xl border border-slate-100 bg-white p-3 text-left transition hover:border-green-300 hover:bg-green-50/40">
                                    <div class="h-14 w-14 shrink-0 overflow-hidden rounded-lg bg-green-50">
                                        <?php if (!empty($p['photo'])): ?>
                                            <img src="<?= h($p['photo']) ?>" alt="<?= h($p['nom_produit']) ?>" class="h-full w-full object-cover" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                            <div class="hidden h-full w-full items-center justify-center text-green-700"><svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4.5 7.8 7.5 4.3 7.5-4.3M12 12v9"/></svg></div>
                                        <?php else: ?>
                                            <div class="flex h-full w-full items-center justify-center text-green-700"><svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4.5 7.8 7.5 4.3 7.5-4.3M12 12v9"/></svg></div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-semibold text-slate-800"><?= h($p['nom_produit']) ?></p>
                                        <p class="mt-1 text-xs font-bold text-green-700"><?= h(formatMontant($p['prix_vente'])) ?></p>
                                        <span class="stock-info mt-1 block text-[10px] text-slate-400">Stock : —</span>
                                    </div>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </section>

                <!-- Colonne droite : panier -->
                <section class="h-fit rounded-2xl border border-slate-100 bg-white p-5 shadow-sm xl:sticky xl:top-24">
                    <div class="mb-4 flex items-center justify-between border-b border-slate-100 pb-4">
                        <div>
                            <h3 class="font-bold text-slate-900">Panier (gros)</h3>
                            <p class="mt-1 text-xs text-slate-400"><span id="nbArticles">0</span> article(s)</p>
                        </div>
                        <button type="button" onclick="viderPanier()" class="rounded-lg bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-100">Vider</button>
                    </div>

                    <ul id="listePanier" class="mb-4 max-h-56 space-y-2 overflow-y-auto text-sm">
                        <li class="py-8 text-center text-xs text-slate-400" id="panierVide">Panier vide</li>
                    </ul>

                    <form method="POST" id="formVente" class="space-y-3 border-t border-slate-100 pt-4">
                        <input type="hidden" name="action" value="vendre">
                        <input type="hidden" name="panier_json" id="panierJson">
                        <input type="hidden" name="succursale_id" id="succursaleIdForm" value="<?= $succursaleDefaut ?>">

                        <div>
                            <label class="mb-1 block text-xs font-semibold text-slate-500">Nom du client / grossiste *</label>
                            <input type="text" name="client_nom" required placeholder="Ex. : Établissement Kabila"
                                   class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-green-500 outline-none">
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold text-slate-500">Téléphone (facultatif)</label>
                            <input type="tel" name="client_telephone" placeholder="+243..."
                                   class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-green-500 outline-none">
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold text-slate-500">Méthode de paiement</label>
                            <select name="methode_paiement" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
                                <option value="Especes">Espèces</option>
                                <option value="Mobile Money">Mobile Money</option>
                                <option value="Carte">Carte</option>
                                <option value="Virement">Virement</option>
                            </select>
                        </div>

                        <!-- Remise globale -->
                        <div class="rounded-xl bg-slate-50 p-3">
                            <p class="text-xs font-semibold text-slate-600 mb-2">Remise globale</p>
                            <div class="grid grid-cols-2 gap-2">
                                <select name="remise_type" id="remiseType" onchange="renderPanier()" class="rounded-lg border border-slate-200 px-2 py-2 text-xs">
                                    <option value="pourcentage">% pourcentage</option>
                                    <option value="montant">Montant fixe</option>
                                </select>
                                <input type="number" name="remise_valeur" id="remiseValeur" value="0" min="0" step="0.01" oninput="renderPanier()"
                                       class="rounded-lg border border-slate-200 px-2 py-2 text-xs">
                            </div>
                        </div>

                        <div class="border-t border-slate-100 pt-3 space-y-1 text-sm">
                            <div class="flex justify-between text-slate-500">
                                <span>Sous-total</span>
                                <span id="sousTotalPanier">0,00</span>
                            </div>
                            <div class="flex justify-between text-slate-500">
                                <span>Remise</span>
                                <span id="remiseAffichee" class="text-amber-700">−0,00</span>
                            </div>
                            <div class="flex justify-between items-center pt-1">
                                <span class="text-sm font-bold text-slate-900">Total</span>
                                <span id="totalPanier" class="text-xl font-extrabold text-green-700">0,00</span>
                            </div>
                        </div>

                        <button type="submit"
                                class="w-full rounded-xl bg-green-700 px-4 py-3 text-sm font-bold text-white hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-50"
                                id="btnValider" disabled>
                            ✓ Valider la vente en gros
                        </button>
                    </form>
                </section>
            </div>

            <!-- Ventes en gros récentes -->
            <section class="mt-7 overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm">
                <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                    <div>
                        <h3 class="font-bold text-slate-900">Ventes en gros récentes</h3>
                        <p class="mt-1 text-xs text-slate-400">15 dernières ventes en gros</p>
                    </div>
                    <span class="rounded-lg bg-green-50 px-3 py-1.5 text-xs font-semibold text-green-700"><?= count($ventesRecentes) ?> vente(s)</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[800px] text-left text-sm">
                        <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                            <tr>
                                <th class="px-5 py-3 font-semibold">Commande</th>
                                <th class="px-5 py-3 font-semibold">Client</th>
                                <th class="px-5 py-3 font-semibold">Point de vente</th>
                                <th class="px-5 py-3 font-semibold">Produits</th>
                                <th class="px-5 py-3 font-semibold">Montant</th>
                                <th class="px-5 py-3 font-semibold">Date</th>
                                <th class="px-5 py-3 text-right font-semibold">Facture</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                        <?php if (empty($ventesRecentes)): ?>
                            <tr><td colspan="7" class="px-5 py-10 text-center text-sm text-slate-400">Aucune vente en gros enregistrée.</td></tr>
                        <?php else: foreach ($ventesRecentes as $v): ?>
                            <tr class="hover:bg-green-50/40">
                                <td class="px-5 py-4 font-bold text-green-700 text-xs"><?= h($v['numero_commande']) ?></td>
                                <td class="px-5 py-4 font-semibold text-slate-800"><?= h(trim($v['prenom'] . ' ' . $v['nom'] . ' ' . $v['postnom'])) ?></td>
                                <td class="px-5 py-4">
                                    <span class="rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600">
                                        <?= h($v['succursale_nom'] ?? 'Centrale') ?>
                                    </span>
                                </td>
                                <td class="px-5 py-4 text-xs text-slate-500"><?= (int)$v['nb_produits'] ?> produit(s)</td>
                                <td class="px-5 py-4 font-bold text-slate-800"><?= h(formatMontant($v['montant_total'])) ?></td>
                                <td class="px-5 py-4 text-xs text-slate-500"><?= h(date('d/m/Y H:i', strtotime($v['date_commande']))) ?></td>
                                <td class="px-5 py-4 text-right">
                                    <a href="facture.php?id=<?= (int)$v['id'] ?>" target="_blank"
                                       class="rounded-lg bg-slate-900 px-3 py-2 text-xs font-bold text-white hover:bg-slate-700">Facture</a>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </main>
</div>
<script>
const stockParSucc = <?= json_encode($stockParSucc, JSON_NUMERIC_CHECK) ?>;
const SUCC_CENTRALE = <?= (int)$succursaleCentraleId ?>;

let panier = [];

function getStock(produitId, succId) {
    if (!stockParSucc[succId]) return 0;
    return stockParSucc[succId][produitId] || 0;
}

function onSuccursaleChange() {
    const succ = parseInt(document.getElementById('selectSucc').value);
    let produitsVisibles = 0;
    document.getElementById('succursaleIdForm').value = succ;
    document.querySelectorAll('#grilleProduits button').forEach(btn => {
        const pid = parseInt(btn.dataset.id);
        const dispo = getStock(pid, succ);
        const info = btn.querySelector('.stock-info');
        info.textContent = 'Stock : ' + dispo;
        info.className = 'shrink-0 text-right text-[10px] stock-info ' + (dispo <= 0 ? 'text-red-500' : 'text-slate-400');
        btn.disabled = dispo <= 0;
        btn.hidden = dispo <= 0;
        btn.style.display = dispo > 0 ? '' : 'none';
        if (dispo > 0) produitsVisibles++;
        btn.classList.toggle('opacity-40', dispo <= 0);
        btn.classList.toggle('cursor-not-allowed', dispo <= 0);
    });
    panier = panier.filter(l => l.quantite <= getStock(l.produit_id, succ));
    let messageVide = document.getElementById('aucunProduitPoint');
    if (!messageVide) {
        messageVide = document.createElement('p');
        messageVide.id = 'aucunProduitPoint';
        messageVide.className = 'col-span-full py-10 text-center text-sm text-slate-400';
        messageVide.textContent = 'Aucun produit disponible dans ce point de vente.';
        document.getElementById('grilleProduits').appendChild(messageVide);
    }
    messageVide.hidden = produitsVisibles > 0;

    if (panier.length > 0) {
        panier.forEach(l => {
            const max = getStock(l.produit_id, succ);
            if (l.quantite > max) l.quantite = max;
        });
        panier = panier.filter(l => l.quantite > 0);
    }
    renderPanier();
}

function ajouterAuPanier(btn) {
    const succ = parseInt(document.getElementById('selectSucc').value);
    const pid = parseInt(btn.dataset.id);
    const dispo = getStock(pid, succ);
    if (dispo <= 0) { window.notifier('Ce produit est en rupture de stock dans ce point de vente.', 'warning'); return; }

    const existing = panier.find(l => l.produit_id === pid);
    if (existing) {
        if (existing.quantite + 1 > dispo) { window.notifier('Stock maximum atteint : ' + dispo + ' unité(s) disponible(s).', 'warning'); return; }
        existing.quantite++;
    } else {
        panier.push({
            produit_id: pid,
            nom: btn.dataset.nom,
            prix: parseFloat(btn.dataset.prix),
            prixNormal: parseFloat(btn.dataset.prix),
            quantite: 1
        });
    }
    renderPanier();
}

function retirerDuPanier(pid) {
    panier = panier.filter(l => l.produit_id !== pid);
    renderPanier();
}

function changerQte(pid, delta) {
    const succ = parseInt(document.getElementById('selectSucc').value);
    const l = panier.find(x => x.produit_id === pid);
    if (!l) return;
    const max = getStock(pid, succ);
    const nv = l.quantite + delta;
    if (nv <= 0) { retirerDuPanier(pid); return; }
    if (nv > max) { window.notifier('Stock maximum atteint : ' + max + ' unité(s) disponible(s).', 'warning'); return; }
    l.quantite = nv;
    renderPanier();
}

function changerPrix(pid, valeur) {
    const l = panier.find(x => x.produit_id === pid);
    if (!l) return;
    const v = parseFloat(valeur);
    if (isNaN(v) || v < 0) { l.prix = l.prixNormal; }
    else { l.prix = v; }
    renderPanier();
}

function viderPanier() {
    if (panier.length === 0) return;
    window.confirmer('Tous les articles ajoutés seront supprimés de cette vente.', () => {
        panier = [];
        renderPanier();
        window.notifier('Le panier a été vidé.', 'success');
    }, { title: 'Vider le panier', confirmLabel: 'Vider le panier', variant: 'danger' });
}

function renderPanier() {
    const ul = document.getElementById('listePanier');
    const nb = panier.reduce((s, l) => s + l.quantite, 0);
    document.getElementById('nbArticles').textContent = nb;

    if (panier.length === 0) {
        ul.innerHTML = '<li class="py-8 text-center text-xs text-slate-400" id="panierVide">Panier vide</li>';
        document.getElementById('sousTotalPanier').textContent = '0,00';
        document.getElementById('remiseAffichee').textContent = '−0,00';
        document.getElementById('totalPanier').textContent = '0,00';
        document.getElementById('btnValider').disabled = true;
        return;
    }

    ul.innerHTML = panier.map(l => `
        <li class="rounded-lg bg-slate-50 px-3 py-2">
            <div class="flex items-center justify-between gap-2">
                <div class="min-w-0 flex-1">
                    <p class="truncate text-xs font-semibold text-slate-800">${escapeHtml(l.nom)}</p>
                    <p class="text-[10px] text-slate-400">Prix normal : ${l.prixNormal.toFixed(2)}</p>
                </div>
                <div class="flex items-center gap-1">
                    <button type="button" onclick="changerQte(${l.produit_id}, -1)" class="flex h-6 w-6 items-center justify-center rounded bg-white text-xs font-bold text-slate-600 hover:bg-slate-200">−</button>
                    <span class="w-6 text-center text-xs font-bold">${l.quantite}</span>
                    <button type="button" onclick="changerQte(${l.produit_id}, 1)" class="flex h-6 w-6 items-center justify-center rounded bg-white text-xs font-bold text-slate-600 hover:bg-slate-200">+</button>
                    <button type="button" onclick="retirerDuPanier(${l.produit_id})" class="ml-1 flex h-6 w-6 items-center justify-center rounded bg-red-50 text-xs text-red-600 hover:bg-red-100">✕</button>
                </div>
            </div>
            <div class="mt-2 flex items-center gap-2">
                <label class="text-[10px] text-slate-500">Prix de gros :</label>
                <input type="number" step="0.01" min="0" value="${l.prix}" onchange="changerPrix(${l.produit_id}, this.value)"
                       class="w-20 rounded border border-slate-200 px-2 py-1 text-xs">
                <span class="text-[10px] text-slate-400">/ unité</span>
            </div>
        </li>
    `).join('');

    // Calcul sous-total
    const sousTotal = panier.reduce((s, l) => s + l.prix * l.quantite, 0);

    // Remise
    const type = document.getElementById('remiseType').value;
    const valeur = parseFloat(document.getElementById('remiseValeur').value) || 0;
    let remise = 0;
    if (valeur > 0) {
        if (type === 'pourcentage') remise = sousTotal * Math.min(valeur, 100) / 100;
        else remise = Math.min(valeur, sousTotal);
    }
    const total = Math.max(0, sousTotal - remise);

    document.getElementById('sousTotalPanier').textContent = sousTotal.toFixed(2).replace('.', ',');
    document.getElementById('remiseAffichee').textContent = '−' + remise.toFixed(2).replace('.', ',');
    document.getElementById('totalPanier').textContent = total.toFixed(2).replace('.', ',');
    document.getElementById('btnValider').disabled = false;
}

function escapeHtml(s) {
    const div = document.createElement('div');
    div.textContent = s;
    return div.innerHTML;
}

function filtrerProduits() {
    const q = document.getElementById('rechercheProduit').value.toLowerCase();
    const succ = parseInt(document.getElementById('selectSucc').value);
    let visibles = 0;
    document.querySelectorAll('#grilleProduits button').forEach(btn => {
        const pid = parseInt(btn.dataset.id);
        const disponible = getStock(pid, succ) > 0;
        const correspond = btn.dataset.nom.toLowerCase().includes(q);
        btn.hidden = !disponible || !correspond;
        btn.style.display = disponible && correspond ? '' : 'none';
        if (disponible && correspond) visibles++;
    });
    const messageVide = document.getElementById('aucunProduitPoint');
    if (messageVide) messageVide.hidden = visibles > 0;
}

document.getElementById('formVente').addEventListener('submit', function(e) {
    if (panier.length === 0) { e.preventDefault(); window.notifier('Ajoutez au moins un produit avant de valider la vente.', 'warning'); return; }
    document.getElementById('panierJson').value = JSON.stringify(panier);
});

onSuccursaleChange();
</script>
</body>
</html>