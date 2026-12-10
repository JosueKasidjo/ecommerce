<?php
require_once __DIR__ . '/config.php';
if (!isset($_SESSION['id_utilisateur'])) { header('Location: login.php'); exit; }

$nomUtilisateur  = $_SESSION['nom'] ?? 'Administrateur';
$roleUtilisateur = $_SESSION['role'] ?? 'Administrateur';
$nomEntreprise   = parametre('nom_entreprise', 'NEXIA');
$devise          = parametre('devise', 'USD');

// ============================================================
// FILTRES : période + succursale
// ============================================================
$periode = $_GET['periode'] ?? '30j';
$succId  = (int)($_GET['succursale'] ?? 0);
$du      = $_GET['du'] ?? '';
$au      = $_GET['au'] ?? '';

$dateDebut = date('Y-m-d');
$dateFin   = date('Y-m-d');

switch ($periode) {
    case 'jour':
        $dateDebut = $dateFin = date('Y-m-d');
        $libellePeriode = "Aujourd'hui";
        break;
    case '7j':
        $dateDebut = date('Y-m-d', strtotime('-6 days'));
        $dateFin   = date('Y-m-d');
        $libellePeriode = "7 derniers jours";
        break;
    case '30j':
        $dateDebut = date('Y-m-d', strtotime('-29 days'));
        $dateFin   = date('Y-m-d');
        $libellePeriode = "30 derniers jours";
        break;
    case 'mois':
        $dateDebut = date('Y-m-01');
        $dateFin   = date('Y-m-t');
        $libellePeriode = "Mois en cours";
        break;
    case 'mois_precedent':
        $dateDebut = date('Y-m-01', strtotime('first day of last month'));
        $dateFin   = date('Y-m-t', strtotime('last day of last month'));
        $libellePeriode = "Mois précédent";
        break;
    case 'personnalise':
        $dateDebut = $du ?: date('Y-m-01');
        $dateFin   = $au ?: date('Y-m-d');
        $libellePeriode = "Du " . date('d/m/Y', strtotime($dateDebut)) . " au " . date('d/m/Y', strtotime($dateFin));
        break;
    default:
        $dateDebut = date('Y-m-d', strtotime('-29 days'));
        $dateFin   = date('Y-m-d');
        $libellePeriode = "30 derniers jours";
}

$succursales = $pdo->query("SELECT id, nom, code FROM succursales WHERE statut='Active' ORDER BY nom")->fetchAll();

// Conditions SQL communes
$condSucc = $succId > 0 ? " AND c.succursale_id = " . (int)$succId : "";
$condSuccD = $succId > 0 ? " AND d.succursale_id = " . (int)$succId : "";

// ============================================================
// 1) VUE D'ENSEMBLE
// ============================================================
$chiffreAffaires = (float)$pdo->query("
    SELECT COALESCE(SUM(montant),0)
    FROM paiements p
    INNER JOIN commandes c ON c.id = p.commande_id
    WHERE p.statut='Valide' AND c.statut != 'Annulee'
      AND DATE(c.date_commande) BETWEEN '$dateDebut' AND '$dateFin'
      $condSucc
")->fetchColumn();

$beneficeEstime = (float)$pdo->query("
    SELECT COALESCE(SUM((dc.prix_unitaire - pr.prix_achat) * dc.quantite), 0)
    FROM details_commande dc
    INNER JOIN commandes c ON c.id = dc.commande_id
    INNER JOIN produits pr ON pr.id = dc.produit_id
    WHERE c.statut = 'Livree'
      AND DATE(c.date_commande) BETWEEN '$dateDebut' AND '$dateFin'
      $condSucc
")->fetchColumn();

$totalDepenses = (float)$pdo->query("
    SELECT COALESCE(SUM(montant),0)
    FROM depenses d
    WHERE DATE(d.date_depense) BETWEEN '$dateDebut' AND '$dateFin'
      $condSuccD
")->fetchColumn();

$resultatNet  = $chiffreAffaires - $totalDepenses;
$nbCommandes  = (int)$pdo->query("
    SELECT COUNT(*) FROM commandes c
    WHERE DATE(c.date_commande) BETWEEN '$dateDebut' AND '$dateFin'
      AND c.statut != 'Annulee'
      $condSucc
")->fetchColumn();
$panierMoyen = $nbCommandes > 0 ? $chiffreAffaires / $nbCommandes : 0;

// Comparaison avec la période précédente (même durée)
$dureeJours = max(1, (strtotime($dateFin) - strtotime($dateDebut)) / 86400 + 1);
$dateDebutPrec = date('Y-m-d', strtotime($dateDebut . ' -' . $dureeJours . ' days'));
$dateFinPrec   = date('Y-m-d', strtotime($dateDebut . ' -1 day'));

$caPrec = (float)$pdo->query("
    SELECT COALESCE(SUM(montant),0)
    FROM paiements p
    INNER JOIN commandes c ON c.id = p.commande_id
    WHERE p.statut='Valide' AND c.statut != 'Annulee'
      AND DATE(c.date_commande) BETWEEN '$dateDebutPrec' AND '$dateFinPrec'
      $condSucc
")->fetchColumn();
$evolution = $caPrec > 0 ? (($chiffreAffaires - $caPrec) / $caPrec) * 100 : 0;

// ============================================================
// 2) VENTES PAR SUCCURSALE
// ============================================================
$ventesParSucc = $pdo->query("
    SELECT s.nom, s.code,
           COUNT(DISTINCT c.id) AS nb_commandes,
           COALESCE(SUM(p.montant),0) AS total
    FROM succursales s
    LEFT JOIN commandes c ON c.succursale_id = s.id
        AND c.statut != 'Annulee'
        AND DATE(c.date_commande) BETWEEN '$dateDebut' AND '$dateFin'
    LEFT JOIN paiements p ON p.commande_id = c.id AND p.statut = 'Valide'
    GROUP BY s.id
    ORDER BY total DESC
")->fetchAll();

// ============================================================
// 3) VENTES PAR CATÉGORIE
// ============================================================
$ventesParCategorie = $pdo->query("
    SELECT COALESCE(cat.nom_categorie, 'Sans catégorie') AS categorie,
           COALESCE(SUM(dc.sous_total),0) AS total,
           COALESCE(SUM(dc.quantite),0) AS quantite
    FROM details_commande dc
    INNER JOIN commandes c ON c.id = dc.commande_id
    INNER JOIN produits pr ON pr.id = dc.produit_id
    LEFT JOIN categories cat ON cat.id = pr.categorie_id
    WHERE c.statut != 'Annulee'
      AND DATE(c.date_commande) BETWEEN '$dateDebut' AND '$dateFin'
      $condSucc
    GROUP BY cat.id
    ORDER BY total DESC
")->fetchAll();

// ============================================================
// 4) TOP 10 PRODUITS
// ============================================================
$topProduits = $pdo->query("
    SELECT pr.nom_produit,
           SUM(dc.quantite) AS quantite,
           SUM(dc.sous_total) AS total
    FROM details_commande dc
    INNER JOIN commandes c ON c.id = dc.commande_id
    INNER JOIN produits pr ON pr.id = dc.produit_id
    WHERE c.statut != 'Annulee'
      AND DATE(c.date_commande) BETWEEN '$dateDebut' AND '$dateFin'
      $condSucc
    GROUP BY pr.id
    ORDER BY quantite DESC
    LIMIT 10
")->fetchAll();

// ============================================================
// 5) TOP 10 CLIENTS
// ============================================================
$topClients = $pdo->query("
    SELECT cl.nom, cl.postnom, cl.prenom, cl.telephone,
           COUNT(DISTINCT c.id) AS nb_commandes,
           COALESCE(SUM(c.montant_total),0) AS total
    FROM clients cl
    INNER JOIN commandes c ON c.client_id = cl.id
    WHERE c.statut != 'Annulee'
      AND DATE(c.date_commande) BETWEEN '$dateDebut' AND '$dateFin'
      $condSucc
    GROUP BY cl.id
    ORDER BY total DESC
    LIMIT 10
")->fetchAll();

// ============================================================
// 6) DÉPENSES PAR CATÉGORIE
// ============================================================
$depensesParCategorie = $pdo->query("
    SELECT categorie, SUM(montant) AS total, COUNT(*) AS nb
    FROM depenses d
    WHERE DATE(d.date_depense) BETWEEN '$dateDebut' AND '$dateFin'
      $condSuccD
    GROUP BY categorie
    ORDER BY total DESC
")->fetchAll();

// ============================================================
// 7) PERFORMANCE DU PERSONNEL (ventes directes par utilisateur)
// ============================================================
$perfPersonnel = $pdo->query("
    SELECT u.nom AS utilisateur, s.nom AS succursale,
           COUNT(DISTINCT c.id) AS nb_ventes,
           COALESCE(SUM(c.montant_total),0) AS total
    FROM commandes c
    INNER JOIN utilisateurs u ON u.succursale_id = c.succursale_id
    LEFT JOIN succursales s ON s.id = c.succursale_id
    WHERE c.statut = 'Livree'
      AND DATE(c.date_commande) BETWEEN '$dateDebut' AND '$dateFin'
      $condSucc
    GROUP BY u.id, s.id
    ORDER BY total DESC
    LIMIT 10
")->fetchAll();

// ============================================================
// 8) EXPORT CSV
// ============================================================
if (isset($_GET['export'])) {
    $type = $_GET['export'];
    $nomFichier = 'rapport_' . $type . '_' . date('Ymd') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nomFichier . '"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8

    switch ($type) {
        case 'succursales':
            fputcsv($out, ['Succursale', 'Code', 'Nb commandes', 'Montant (' . $devise . ')']);
            foreach ($ventesParSucc as $v) {
                fputcsv($out, [$v['nom'], $v['code'], $v['nb_commandes'], number_format((float)$v['total'], 2, ',', '')]);
            }
            break;
        case 'produits':
            fputcsv($out, ['Produit', 'Quantité vendue', 'Montant (' . $devise . ')']);
            foreach ($topProduits as $p) {
                fputcsv($out, [$p['nom_produit'], $p['quantite'], number_format((float)$p['total'], 2, ',', '')]);
            }
            break;
        case 'clients':
            fputcsv($out, ['Client', 'Téléphone', 'Nb commandes', 'Montant (' . $devise . ')']);
            foreach ($topClients as $c) {
                fputcsv($out, [trim($c['prenom'] . ' ' . $c['nom'] . ' ' . $c['postnom']), $c['telephone'], $c['nb_commandes'], number_format((float)$c['total'], 2, ',', '')]);
            }
            break;
        case 'depenses':
            fputcsv($out, ['Catégorie', 'Nb dépenses', 'Montant (' . $devise . ')']);
            foreach ($depensesParCategorie as $d) {
                fputcsv($out, [$d['categorie'], $d['nb'], number_format((float)$d['total'], 2, ',', '')]);
            }
            break;
    }
    fclose($out);
    exit;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports | <?= h($nomEntreprise) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
<div class="min-h-screen md:flex">

    <!-- Aside -->
    <aside class="w-full bg-green-950 text-white md:fixed md:inset-y-0 md:left-0 md:flex md:w-64 md:flex-col">
        <div class="flex items-center gap-3 border-b border-white/10 px-6 py-5">
            <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-green-500 text-xl font-black"><?= h(strtoupper(substr($nomEntreprise,0,1))) ?></div>
            <div>
                <p class="text-lg font-extrabold tracking-wide"><?= h($nomEntreprise) ?></p>
                <p class="text-xs text-green-200">Administration</p>
            </div>
        </div>
       <?php include __DIR__ . '/_aside.php'; ?>
    </aside>

    <main class="min-w-0 flex-1 md:ml-64">
        <header class="sticky top-0 z-20 flex items-center justify-between border-b border-slate-200 bg-white/95 px-5 py-4 backdrop-blur sm:px-8">
            <div>
                <p class="text-xs font-medium text-slate-400">Administration / Analyses</p>
                <h1 class="mt-1 text-xl font-extrabold text-slate-900 sm:text-2xl">Rapports & Statistiques</h1>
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

            <!-- Barre de filtres -->
            <section class="mb-7 rounded-2xl border border-slate-100 bg-white p-4 shadow-sm">
                <form method="GET" class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                    <div>
                        <label class="mb-1 block text-xs font-semibold text-slate-500">Période</label>
                        <select name="periode" onchange="this.form.submit()" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm">
                            <option value="jour" <?= $periode==='jour'?'selected':'' ?>>Aujourd'hui</option>
                            <option value="7j" <?= $periode==='7j'?'selected':'' ?>>7 derniers jours</option>
                            <option value="30j" <?= $periode==='30j'?'selected':'' ?>>30 derniers jours</option>
                            <option value="mois" <?= $periode==='mois'?'selected':'' ?>>Mois en cours</option>
                            <option value="mois_precedent" <?= $periode==='mois_precedent'?'selected':'' ?>>Mois précédent</option>
                            <option value="personnalise" <?= $periode==='personnalise'?'selected':'' ?>>Personnalisé</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold text-slate-500">Point de vente</label>
                        <select name="succursale" onchange="this.form.submit()" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm">
                            <option value="0">Tous les points de vente</option>
                            <?php foreach ($succursales as $s): ?>
                                <option value="<?= (int)$s['id'] ?>" <?= $succId===(int)$s['id']?'selected':'' ?>><?= h($s['nom']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if ($periode === 'personnalise'): ?>
                        <div>
                            <label class="mb-1 block text-xs font-semibold text-slate-500">Du</label>
                            <input type="date" name="du" value="<?= h($dateDebut) ?>" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm">
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold text-slate-500">Au</label>
                            <input type="date" name="au" value="<?= h($dateFin) ?>" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm">
                        </div>
                    <?php endif; ?>
                    <div class="sm:col-span-4 flex flex-wrap items-center justify-between gap-2 pt-1">
                        <p class="text-xs text-slate-400">📅 <?= h($libellePeriode) ?> · <?= $succId > 0 ? 'Point de vente sélectionné' : 'Tous les points de vente' ?></p>
                        <button class="rounded-xl bg-green-700 px-5 py-2 text-xs font-bold text-white hover:bg-green-800">Appliquer</button>
                    </div>
                </form>
            </section>

            <!-- Vue d'ensemble -->
            <section class="mb-7 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between">
                        <span class="text-sm text-slate-500">Chiffre d'affaires</span>
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-green-100 text-green-700">＄</span>
                    </div>
                    <p class="mt-4 text-2xl font-extrabold text-green-700"><?= h(formatMontant($chiffreAffaires)) ?></p>
                    <p class="mt-1 text-xs <?= $evolution >= 0 ? 'text-green-600' : 'text-red-600' ?>">
                        <?= $evolution >= 0 ? '▲' : '▼' ?> <?= number_format(abs($evolution), 1, ',', ' ') ?>% vs période préc.
                    </p>
                </div>
                <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between">
                        <span class="text-sm text-slate-500">Dépenses</span>
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-red-100 text-red-700">📉</span>
                    </div>
                    <p class="mt-4 text-2xl font-extrabold text-red-600"><?= h(formatMontant($totalDepenses)) ?></p>
                    <p class="mt-1 text-xs text-slate-400">Sur la période</p>
                </div>
                <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between">
                        <span class="text-sm text-slate-500">Résultat net</span>
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-100 text-emerald-700">✓</span>
                    </div>
                    <p class="mt-4 text-2xl font-extrabold <?= $resultatNet >= 0 ? 'text-green-700' : 'text-red-600' ?>">
                        <?= h(formatMontant($resultatNet)) ?>
                    </p>
                    <p class="mt-1 text-xs text-slate-400">CA − dépenses</p>
                </div>
                <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between">
                        <span class="text-sm text-slate-500">Commandes</span>
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-blue-100 text-blue-700">🛒</span>
                    </div>
                    <p class="mt-4 text-2xl font-extrabold text-slate-900"><?= number_format($nbCommandes, 0, ',', ' ') ?></p>
                    <p class="mt-1 text-xs text-slate-400">Panier moyen : <?= h(formatMontant($panierMoyen)) ?></p>
                </div>
            </section>

            <section class="mb-7 flex flex-col gap-4 rounded-2xl border border-emerald-100 bg-white p-5 shadow-sm sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-center gap-3">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-emerald-100 text-emerald-700">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M16 8.5c-.7-.7-1.8-1-3.3-1-1.7 0-2.7.7-2.7 1.8 0 2.9 6.3 1 6.3 4.2 0 1.2-1.2 2-3.1 2-1.4 0-2.6-.4-3.4-1.2M12 5.5v13"/></svg>
                    </span>
                    <div>
                        <h2 class="font-bold text-slate-900">Bénéfice estimé sur les ventes livrées</h2>
                        <p class="mt-1 text-xs text-slate-500">Prix de vente − prix d'achat actuel, selon la période et le point de vente sélectionnés.</p>
                    </div>
                </div>
                <p class="text-2xl font-extrabold <?= $beneficeEstime >= 0 ? 'text-emerald-700' : 'text-red-600' ?>">
                    <?= h(formatMontant($beneficeEstime)) ?>
                </p>
            </section>

            <!-- Ventes par succursale + catégorie -->
            <section class="mb-7 grid grid-cols-1 gap-6 xl:grid-cols-2">

                <div class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm">
                    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                        <div>
                            <h3 class="font-bold text-slate-900">Ventes par point de vente</h3>
                            <p class="mt-1 text-xs text-slate-400"><?= count($ventesParSucc) ?> établissement(s)</p>
                        </div>
                        <a href="?<?= http_build_query(array_merge($_GET, ['export'=>'succursales'])) ?>" class="rounded-lg bg-slate-900 px-3 py-2 text-xs font-bold text-white hover:bg-slate-700">CSV</a>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="px-5 py-3">Succursale</th>
                                    <th class="px-5 py-3">Cmd</th>
                                    <th class="px-5 py-3 text-right">Montant</th>
                                    <th class="px-5 py-3 text-right">%</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                            <?php if (empty($ventesParSucc)): ?>
                                <tr><td colspan="4" class="px-5 py-8 text-center text-slate-400">Aucune donnée.</td></tr>
                            <?php else: foreach ($ventesParSucc as $v): 
                                $pct = $chiffreAffaires > 0 ? ((float)$v['total'] / $chiffreAffaires) * 100 : 0; ?>
                                <tr class="hover:bg-green-50/40">
                                    <td class="px-5 py-3">
                                        <p class="font-semibold"><?= h($v['nom']) ?></p>
                                        <p class="text-xs text-slate-400"><?= h($v['code']) ?></p>
                                    </td>
                                    <td class="px-5 py-3"><span class="rounded-lg bg-slate-100 px-2 py-1 text-xs font-bold"><?= (int)$v['nb_commandes'] ?></span></td>
                                    <td class="px-5 py-3 text-right font-bold text-green-700"><?= h(formatMontant($v['total'])) ?></td>
                                    <td class="px-5 py-3 text-right text-xs text-slate-500"><?= number_format($pct, 1, ',', ' ') ?>%</td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm">
                    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                        <div>
                            <h3 class="font-bold text-slate-900">Ventes par catégorie</h3>
                            <p class="mt-1 text-xs text-slate-400">Répartition du chiffre d'affaires</p>
                        </div>
                    </div>
                    <div class="p-5 space-y-3">
                        <?php if (empty($ventesParCategorie)): ?>
                            <p class="text-center text-sm text-slate-400 py-4">Aucune donnée.</p>
                        <?php else: foreach ($ventesParCategorie as $vc):
                            $pct = $chiffreAffaires > 0 ? ((float)$vc['total'] / $chiffreAffaires) * 100 : 0; ?>
                            <div>
                                <div class="flex justify-between text-sm mb-1">
                                    <span class="font-semibold text-slate-700"><?= h($vc['categorie']) ?></span>
                                    <span class="text-slate-600"><?= h(formatMontant($vc['total'])) ?></span>
                                </div>
                                <div class="h-2 w-full rounded-full bg-slate-100">
                                    <div class="h-2 rounded-full bg-green-600" style="width: <?= number_format($pct, 1, '.', '') ?>%"></div>
                                </div>
                                <p class="text-xs text-slate-400 mt-0.5"><?= (int)$vc['quantite'] ?> unités · <?= number_format($pct, 1, ',', ' ') ?>%</p>
                            </div>
                        <?php endforeach; endif; ?>
                    </div>
                </div>
            </section>

            <!-- Top produits + top clients -->
            <section class="mb-7 grid grid-cols-1 gap-6 xl:grid-cols-2">

                <div class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm">
                    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                        <h3 class="font-bold text-slate-900">Top 10 produits vendus</h3>
                        <a href="?<?= http_build_query(array_merge($_GET, ['export'=>'produits'])) ?>" class="rounded-lg bg-slate-900 px-3 py-2 text-xs font-bold text-white hover:bg-slate-700">CSV</a>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="px-5 py-3">#</th>
                                    <th class="px-5 py-3">Produit</th>
                                    <th class="px-5 py-3 text-right">Qté</th>
                                    <th class="px-5 py-3 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                            <?php if (empty($topProduits)): ?>
                                <tr><td colspan="4" class="px-5 py-8 text-center text-slate-400">Aucune vente.</td></tr>
                            <?php else: $i=1; foreach ($topProduits as $p): ?>
                                <tr class="hover:bg-green-50/40">
                                    <td class="px-5 py-3 text-xs font-bold text-slate-400"><?= $i++ ?></td>
                                    <td class="px-5 py-3 font-semibold"><?= h($p['nom_produit']) ?></td>
                                    <td class="px-5 py-3 text-right"><span class="rounded-lg bg-slate-100 px-2 py-1 text-xs font-bold"><?= (int)$p['quantite'] ?></span></td>
                                    <td class="px-5 py-3 text-right font-bold text-green-700"><?= h(formatMontant($p['total'])) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm">
                    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                        <h3 class="font-bold text-slate-900">Top 10 clients</h3>
                        <a href="?<?= http_build_query(array_merge($_GET, ['export'=>'clients'])) ?>" class="rounded-lg bg-slate-900 px-3 py-2 text-xs font-bold text-white hover:bg-slate-700">CSV</a>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="px-5 py-3">Client</th>
                                    <th class="px-5 py-3">Cmd</th>
                                    <th class="px-5 py-3 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                            <?php if (empty($topClients)): ?>
                                <tr><td colspan="3" class="px-5 py-8 text-center text-slate-400">Aucun client sur la période.</td></tr>
                            <?php else: foreach ($topClients as $c): ?>
                                <tr class="hover:bg-green-50/40">
                                    <td class="px-5 py-3">
                                        <p class="font-semibold"><?= h(trim($c['prenom'] . ' ' . $c['nom'] . ' ' . $c['postnom'])) ?></p>
                                        <p class="text-xs text-slate-400"><?= h($c['telephone']) ?></p>
                                    </td>
                                    <td class="px-5 py-3"><span class="rounded-lg bg-slate-100 px-2 py-1 text-xs font-bold"><?= (int)$c['nb_commandes'] ?></span></td>
                                    <td class="px-5 py-3 text-right font-bold text-green-700"><?= h(formatMontant($c['total'])) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Dépenses par catégorie + performance personnel -->
            <section class="grid grid-cols-1 gap-6 xl:grid-cols-2">

                <div class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm">
                    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                        <h3 class="font-bold text-slate-900">Dépenses par catégorie</h3>
                        <a href="?<?= http_build_query(array_merge($_GET, ['export'=>'depenses'])) ?>" class="rounded-lg bg-slate-900 px-3 py-2 text-xs font-bold text-white hover:bg-slate-700">CSV</a>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="px-5 py-3">Catégorie</th>
                                    <th class="px-5 py-3">Nb</th>
                                    <th class="px-5 py-3 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                            <?php if (empty($depensesParCategorie)): ?>
                                <tr><td colspan="3" class="px-5 py-8 text-center text-slate-400">Aucune dépense sur la période.</td></tr>
                            <?php else: foreach ($depensesParCategorie as $d): ?>
                                <tr class="hover:bg-green-50/40">
                                    <td class="px-5 py-3 font-semibold"><?= h($d['categorie']) ?></td>
                                    <td class="px-5 py-3"><span class="rounded-lg bg-amber-50 px-2 py-1 text-xs font-bold text-amber-700"><?= (int)$d['nb'] ?></span></td>
                                    <td class="px-5 py-3 text-right font-bold text-red-600">−<?= h(formatMontant($d['total'])) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm">
                    <div class="border-b border-slate-100 px-5 py-4">
                        <h3 class="font-bold text-slate-900">Performance du personnel</h3>
                        <p class="mt-1 text-xs text-slate-400">Ventes directes (Livrées) par utilisateur</p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="px-5 py-3">Utilisateur</th>
                                    <th class="px-5 py-3">Succursale</th>
                                    <th class="px-5 py-3 text-right">Ventes</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                            <?php if (empty($perfPersonnel)): ?>
                                <tr><td colspan="3" class="px-5 py-8 text-center text-slate-400">Aucune vente directe sur la période.</td></tr>
                            <?php else: foreach ($perfPersonnel as $p): ?>
                                <tr class="hover:bg-green-50/40">
                                    <td class="px-5 py-3 font-semibold"><?= h($p['utilisateur']) ?></td>
                                    <td class="px-5 py-3 text-xs text-slate-500"><?= h($p['succursale'] ?? '—') ?></td>
                                    <td class="px-5 py-3 text-right font-bold text-green-700">
                                        <?= h(formatMontant($p['total'])) ?>
                                        <span class="ml-2 text-xs text-slate-400">(<?= (int)$p['nb_ventes'] ?>)</span>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Pied de page -->
            <footer class="py-7 text-center text-xs text-slate-400">
                Rapport généré le <?= h(date('d/m/Y à H:i')) ?> · <?= h($nomEntreprise) ?>
            </footer>
        </div>
    </main>
</div>
</body>
</html>