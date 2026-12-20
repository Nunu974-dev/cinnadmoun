<?php
// API du panneau admin : commandes, clients, devis, factures, réglages.
// Authentification par session + jeton CSRF. Données dans api/orders/ et api/data/ (inaccessibles depuis le web).
require __DIR__ . '/lib.php';
date_default_timezone_set('Indian/Reunion');

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('cm_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

$action = $_GET['action'] ?? '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$body   = $isPost ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];

const ORDER_STATUSES = ['nouvelle' => 'Nouvelle', 'preparation' => 'En préparation', 'prete' => 'Prête', 'livree' => 'Livrée', 'annulee' => 'Annulée'];
const QUOTE_STATUSES = ['brouillon', 'envoye', 'accepte', 'refuse'];
const INVOICE_STATUSES = ['emise', 'payee', 'annulee'];

// ---------- Connexion ----------
function login_throttle_key(): string { return hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|admin'); }

if ($action === 'login') {
    if (!$isPost) json_out(405, ['error' => 'Méthode non autorisée']);
    $key = login_throttle_key();
    $att = store_read('login')[$key] ?? ['n' => 0, 't' => 0];
    if ($att['n'] >= 5 && time() - $att['t'] < 900) json_out(429, ['error' => 'Trop de tentatives. Réessayez dans 15 minutes.']);
    $hash = cfg()['admin_password_hash'] ?? '';
    $ok = $hash && password_verify((string)($body['password'] ?? ''), $hash);
    store_update('login', function (array $all) use ($key, $ok, $att) {
        foreach ($all as $k => $v) if (time() - ($v['t'] ?? 0) > 900) unset($all[$k]);
        if ($ok) unset($all[$key]); else $all[$key] = ['n' => (time() - $att['t'] < 900 ? $att['n'] : 0) + 1, 't' => time()];
        return $all;
    });
    if (!$ok) { app_log('ADMIN connexion refusée'); json_out(401, ['error' => 'Mot de passe incorrect']); }
    session_regenerate_id(true);
    $_SESSION['auth'] = true;
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    app_log('ADMIN connexion réussie');
    json_out(200, ['ok' => true, 'csrf' => $_SESSION['csrf']]);
}

if ($action === 'me') {
    if (empty($_SESSION['auth'])) json_out(200, ['auth' => false]);
    json_out(200, ['auth' => true, 'csrf' => $_SESSION['csrf']]);
}

if (empty($_SESSION['auth'])) json_out(401, ['error' => 'Non connecté']);
if ($isPost && !hash_equals($_SESSION['csrf'] ?? '', $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) json_out(403, ['error' => 'Session expirée, rechargez la page']);

// ---------- Utilitaires ----------
function valid_id(string $id, int $len): bool { return (bool)preg_match('/^[a-f0-9]{' . $len . '}$/', $id); }
function cents($v): int { return (int)round((float)str_replace(',', '.', (string)$v) * 100); }

function settings(): array {
    $defaults = [
        'business_name' => "Cinnad'moun", 'legal_name' => 'Pizza Club', 'address' => "43 rue du Four à Chaux\n97410 Saint-Pierre",
        'siret' => '88242155500013', 'legal_form' => 'SAS au capital de 1 000 €', 'rcs' => 'RCS Saint-Pierre 882 421 555', 'vat_number' => 'FR41882421555',
        'phone' => '+262 692 63 03 64', 'email' => 'contact@cinnadmoun.re',
        'vat_rate' => 2.1, 'vat_mention' => '',
        'iban' => '', 'bic' => '', 'account_holder' => 'S.A.S. PIZZA CLUB', 'transfer_note' => "Merci d'indiquer le numéro de la facture dans le libellé du virement.",
        'quote_validity_days' => 30, 'payment_terms' => 'Paiement à réception de facture',
        'footer' => '',
    ];
    $saved = store_read('settings');
    // Un réglage enregistré vide ne doit pas effacer l'identité de l'émetteur
    foreach (['business_name', 'legal_name', 'legal_form', 'account_holder', 'transfer_note', 'address', 'siret', 'rcs', 'vat_number'] as $k) if (trim((string)($saved[$k] ?? '')) === '') unset($saved[$k]);
    // Ancien numéro (fabrication) enregistré avant le changement : on applique le numéro du service commercial
    if (preg_replace('/\D+/', '', (string)($saved['phone'] ?? '')) === '262692377243') unset($saved['phone']);
    return array_merge($defaults, $saved);
}

// Recalcule les totaux côté serveur (en centimes) : on ne fait jamais confiance au navigateur.
function doc_totals(array $d, array $s): array {
    $sum = 0; $lines = [];
    foreach ($d['lines'] as $l) {
        $t = (int)round((float)$l['qty'] * cents($l['price']));
        $sum += $t;
        $lines[] = ['label' => $l['label'], 'qty' => (float)$l['qty'], 'price' => cents($l['price']) / 100, 'total' => $t / 100];
    }
    $discount = min(max(0, cents($d['discount'] ?? 0)), $sum);
    $ht = $sum - $discount;                       // les prix saisis sont HT
    $rate = (float)($d['vat_rate'] ?? $s['vat_rate']);
    $vat = $rate > 0 ? (int)round($ht * $rate / 100) : 0;
    $total = $ht + $vat;                          // TTC
    $paid = min(max(0, cents($d['deposit_paid'] ?? 0)), $total);
    return ['lines' => $lines, 'subtotal' => $sum / 100, 'discount' => $discount / 100, 'total' => $total / 100,
            'deposit_paid' => $paid / 100, 'due' => ($total - $paid) / 100, 'ht' => $ht / 100, 'vat' => $vat / 100];
}

function clean_lines($lines): array {
    $out = [];
    foreach ((array)$lines as $l) {
        $label = trim((string)($l['label'] ?? ''));
        $qty = (float)str_replace(',', '.', (string)($l['qty'] ?? 0));
        if ($label === '' && $qty == 0) continue;
        if ($label === '') json_out(400, ['error' => 'Une ligne n\'a pas de désignation']);
        if ($qty <= 0) json_out(400, ['error' => "Quantité invalide pour « $label »"]);
        $price = cents($l['price'] ?? 0);
        if ($price < 0) json_out(400, ['error' => "Prix négatif pour « $label » (utilisez la remise)"]);
        $out[] = ['label' => mb_substr($label, 0, 300), 'qty' => $qty, 'price' => $price / 100];
    }
    if (!$out) json_out(400, ['error' => 'Ajoutez au moins une ligne']);
    return $out;
}

function find_client(string $id): ?array {
    foreach (store_read('clients') as $c) if (($c['id'] ?? '') === $id) return $c;
    return null;
}

function find_doc(string $id): ?array {
    foreach (store_read('documents') as $d) if (($d['id'] ?? '') === $id) return $d;
    return null;
}

function next_number(string $type): string {
    $year = date('Y'); $n = 0;
    store_update('counters', function (array $c) use ($type, $year, &$n) {
        $k = "$type:$year"; $c[$k] = ($c[$k] ?? 0) + 1; $n = $c[$k]; return $c;
    });
    return ($type === 'invoice' ? 'FAC' : 'DEV') . "-$year-" . str_pad((string)$n, 3, '0', STR_PAD_LEFT);
}

function order_summary(string $id, array $o): array {
    $ci = $o['customerInfo'] ?? []; $ord = $o['orderDetails'] ?? [];
    $adm = $o['admin'] ?? [];
    $total = (float)($ord['total'] ?? 0);
    $deposit = (float)($o['depositPaid'] ?? ($ord['deposit'] ?? 0));
    return [
        'id' => $id, 'created' => $o['created'] ?? '', 'paid' => $o['paid'] ?? null, 'paidAt' => $o['paidAt'] ?? '',
        'name' => trim(($ci['firstName'] ?? '') . ' ' . ($ci['lastName'] ?? '')), 'email' => $ci['email'] ?? '', 'phone' => $ci['phone'] ?? '',
        'zone' => $ci['zone'] ?? '', 'pickupPoint' => $ci['pickupPoint'] ?? '', 'deliveryDate' => $ci['deliveryDate'] ?? '', 'message' => $ci['message'] ?? '',
        'products' => $ord['products'] ?? [], 'deliveryFee' => (float)($ord['deliveryFee'] ?? 0),
        'total' => $total, 'deposit' => $deposit, 'balance' => max(0, round($total - $deposit, 2)),
        'status' => $adm['status'] ?? 'nouvelle', 'balancePaid' => !empty($adm['balancePaid']), 'notes' => $adm['notes'] ?? '',
        'tally' => production_tally($ord), 'manual' => !empty($o['manual']), 'client_id' => $o['client_id'] ?? '',
    ];
}

function all_orders(): array {
    $out = [];
    foreach (glob(order_dir() . '/*.json') ?: [] as $f) {
        $id = basename($f, '.json');
        if (!valid_id($id, 16)) continue;
        $o = order_load($id);
        if ($o && !empty($o['orderDetails']['products'])) $out[] = order_summary($id, $o);
    }
    usort($out, fn($a, $b) => strcmp($b['created'], $a['created']));
    return $out;
}

// ---------- Rendu d'un devis / facture (HTML autonome, imprimable en PDF) ----------
function doc_html(array $d, bool $email = false): string {
    $s = settings(); $t = doc_totals($d, $s);
    $rate = (float)($d['vat_rate'] ?? $s['vat_rate']);
    $isInv = $d['type'] === 'invoice';
    $title = $isInv ? 'FACTURE' : 'DEVIS';
    $c = $d['client'] ?? [];
    $rows = '';
    foreach ($t['lines'] as $l) {
        $qty = rtrim(rtrim(number_format($l['qty'], 2, ',', ''), '0'), ',');
        $rows .= '<tr><td>' . nl2br(esc($l['label'])) . '</td><td class="r">' . esc($qty) . '</td><td class="r">' . eur($l['price']) . '</td><td class="r">' . eur($l['total']) . '</td></tr>';
    }
    $tot = '<tr><td>Sous-total HT</td><td class="r">' . eur($t['subtotal']) . '</td></tr>';
    if ($t['discount'] > 0) $tot .= '<tr><td>Remise</td><td class="r">− ' . eur($t['discount']) . '</td></tr>';
    if ($rate > 0) $tot .= '<tr><td>Total HT</td><td class="r">' . eur($t['ht']) . '</td></tr><tr><td>TVA ' . esc(rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ',')) . ' %</td><td class="r">' . eur($t['vat']) . '</td></tr>';
    $tot .= '<tr class="grand"><td>Total TTC</td><td class="r">' . eur($t['total']) . '</td></tr>';
    if ($t['deposit_paid'] > 0) $tot .= '<tr><td>Acompte déjà réglé</td><td class="r">− ' . eur($t['deposit_paid']) . '</td></tr><tr class="grand"><td>' . ($isInv ? 'Reste à payer' : 'Reste à régler') . '</td><td class="r">' . eur($t['due']) . '</td></tr>';

    $seller = '<strong>' . esc($s['business_name']) . '</strong>';
    if ($s['address']) $seller .= '<br>' . nl2br(esc($s['address']));
    $seller .= '<br>' . esc($s['phone']) . ' · ' . esc($s['email']);
    // Mentions légales obligatoires, en petits caractères
    $legal = array_filter([
        trim($s['legal_name'] . ($s['legal_form'] ? ', ' . $s['legal_form'] : '')),
        $s['siret'] ? 'SIRET ' . $s['siret'] : '', $s['rcs'], $s['vat_number'] ? 'N° TVA ' . $s['vat_number'] : '',
    ]);

    $buyer = '<strong>' . esc($c['name'] ?? '') . '</strong>';
    if (!empty($c['company'])) $buyer .= '<br>' . esc($c['company']);
    if (!empty($c['address'])) $buyer .= '<br>' . nl2br(esc($c['address']));
    if (!empty($c['siret'])) $buyer .= '<br>SIRET : ' . esc($c['siret']);
    if (!empty($c['email'])) $buyer .= '<br>' . esc($c['email']);
    if (!empty($c['phone'])) $buyer .= '<br>' . esc($c['phone']);

    $meta = '<div><span>Date</span> ' . esc(fr_date($d['date'], true)) . '</div>';
    if ($isInv && !empty($d['due_date'])) $meta .= '<div><span>Échéance</span> ' . esc(fr_date($d['due_date'], true)) . '</div>';
    if (!$isInv && !empty($d['valid_until'])) $meta .= '<div><span>Valable jusqu\'au</span> ' . esc(fr_date($d['valid_until'], true)) . '</div>';
    if (!empty($d['ref_number'])) $meta .= '<div><span>Réf.</span> ' . esc($d['ref_number']) . '</div>';

    $foot = '';
    if ($rate <= 0 && $s['vat_mention']) $foot .= '<p>' . esc($s['vat_mention']) . '</p>';
    if (!empty($d['notes'])) $foot .= '<p>' . nl2br(esc($d['notes'])) . '</p>';
    if ($isInv) {
        if ($s['payment_terms']) $foot .= '<p><strong>Conditions de paiement :</strong> ' . esc($s['payment_terms']) . '</p>';
        if ($s['iban']) $foot .= '<div class="pay"><strong>Paiement par virement bancaire</strong><br>'
            . ($s['account_holder'] ? 'Titulaire — ' . esc($s['account_holder']) . '<br>' : '')
            . 'IBAN — ' . esc($s['iban']) . ($s['bic'] ? '<br>BIC — ' . esc($s['bic']) : '')
            . ($s['transfer_note'] ? '<br><em>' . esc($s['transfer_note']) . '</em>' : '') . '</div>';
    } else {
        $foot .= '<div class="sign"><p>Bon pour accord — date et signature du client :</p></div>';
    }
    if ($s['footer']) $foot .= '<p class="small">' . nl2br(esc($s['footer'])) . '</p>';
    if ($legal) $foot .= '<p class="small legal">' . esc(implode(' — ', $legal)) . '</p>';

    $css = 'body{font-family:Helvetica,Arial,sans-serif;color:#2C2C2C;margin:0;background:#f4f1ea}.page{max-width:780px;margin:0 auto;background:#fff;padding:40px 44px}'
        . 'table{width:100%;border-collapse:collapse}.head{width:100%}.head td{vertical-align:top}.head td.meta{text-align:right}h1{margin:0;font-size:30px;letter-spacing:3px;color:#6B4E2B}'
        . '.logo{display:block;height:64px;width:auto;margin:0 0 14px 0}.num{font-size:15px;margin-top:4px}.meta div{font-size:13px;margin-top:3px}.meta span{color:#777;display:inline-block;min-width:110px}'
        . '.parties{width:100%;margin:28px 0;font-size:13px;line-height:1.55}.parties td{vertical-align:top;width:50%;padding-right:20px}.parties h4{margin:0 0 6px;color:#8B6F47;font-size:11px;letter-spacing:1.5px;text-transform:uppercase}'
        . '.lines th{background:#F5F1E8;text-align:left;font-size:12px;padding:8px;color:#6B4E2B}.lines td{padding:9px 8px;border-bottom:1px solid #eee;font-size:13px;vertical-align:top}.r{text-align:right}.lines th.r{text-align:right}'
        . '.tot{width:300px;margin:18px 0 0 auto;font-size:13px}.tot td{padding:5px 8px}.tot .grand td{font-weight:bold;font-size:15px;border-top:2px solid #6B4E2B}'
        . '.pay{background:#F5F1E8;border-radius:6px;padding:12px 14px;margin:14px 0;line-height:1.7}.legal{margin-top:26px;padding-top:10px;border-top:1px solid #eee;text-align:center}.foot{margin-top:30px;font-size:12px;line-height:1.6;color:#444}.small{color:#888;font-size:11px}.sign{margin-top:26px;border:1px dashed #bbb;height:90px;padding:8px}'
        . '.bar{max-width:780px;margin:0 auto;padding:12px 0;text-align:right}.bar button{background:#6B4E2B;color:#fff;border:0;padding:10px 18px;border-radius:6px;font-size:14px;cursor:pointer}'
        . '@media print{body{background:#fff}.bar{display:none}.page{padding:0;max-width:none}}';

    $doc = '<div class="page"><table class="head"><tr><td><img class="logo" src="https://cinnadmoun.re/img/Logo.png" alt="' . esc($s['business_name']) . '"><h1>' . $title . '</h1><div class="num">N° ' . esc($d['number']) . '</div></td><td class="meta">' . $meta . '</td></tr></table>'
        . '<table class="parties"><tr><td><h4>Émetteur</h4>' . $seller . '</td><td><h4>Client</h4>' . $buyer . '</td></tr></table>'
        . '<table class="lines"><thead><tr><th>Désignation</th><th class="r">Qté</th><th class="r">Prix unit. HT</th><th class="r">Total HT</th></tr></thead><tbody>' . $rows . '</tbody></table>'
        . '<table class="tot">' . $tot . '</table><div class="foot">' . $foot . '</div></div>';

    if ($email) return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>' . $css . '</style></head><body>' . $doc . '</body></html>';
    return '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>'
        . esc($d['number']) . '</title><style>' . $css . '</style></head><body><div class="bar"><button onclick="window.print()">Imprimer / Enregistrer en PDF</button></div>' . $doc . '</body></html>';
}

// ---------- Email envoyé au client : mise en page compatible Gmail / Outlook (tableaux + styles en ligne) ----------
function doc_email_html(array $d, string $msg = ''): string {
    $s = settings(); $t = doc_totals($d, $s);
    $rate = (float)($d['vat_rate'] ?? $s['vat_rate']);
    $isInv = $d['type'] === 'invoice';
    $label = $isInv ? 'Facture' : 'Devis';
    $c = $d['client'] ?? [];
    $brown = '#6B4E2B'; $cream = '#F5F1E8'; $gold = '#8B6F47';
    $font = "font-family:Helvetica,Arial,sans-serif;";
    $rate_txt = rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ',');

    $rows = '';
    foreach ($t['lines'] as $l) {
        $qty = rtrim(rtrim(number_format($l['qty'], 2, ',', ''), '0'), ',');
        $rows .= '<tr><td style="padding:10px 8px;border-bottom:1px solid #eee;font-size:14px;color:#2C2C2C">' . nl2br(esc($l['label'])) . '</td>'
            . '<td align="right" style="padding:10px 8px;border-bottom:1px solid #eee;font-size:14px;color:#2C2C2C">' . esc($qty) . '</td>'
            . '<td align="right" style="padding:10px 8px;border-bottom:1px solid #eee;font-size:14px;color:#2C2C2C;white-space:nowrap">' . eur($l['price']) . '</td>'
            . '<td align="right" style="padding:10px 8px;border-bottom:1px solid #eee;font-size:14px;color:#2C2C2C;white-space:nowrap">' . eur($l['total']) . '</td></tr>';
    }
    $tr = function (string $a, string $b, bool $bold = false) use ($brown) {
        $st = $bold ? "padding:10px 8px;font-size:16px;font-weight:bold;color:$brown;border-top:2px solid $brown" : 'padding:4px 8px;font-size:14px;color:#444';
        return '<tr><td style="' . $st . '">' . $a . '</td><td align="right" style="' . $st . ';white-space:nowrap">' . $b . '</td></tr>';
    };
    $tot = $tr('Sous-total HT', eur($t['subtotal']));
    if ($t['discount'] > 0) $tot .= $tr('Remise', '− ' . eur($t['discount']));
    if ($rate > 0) $tot .= $tr('Total HT', eur($t['ht'])) . $tr('TVA ' . esc($rate_txt) . ' %', eur($t['vat']));
    $tot .= $tr('Total TTC', eur($t['total']), true);
    if ($t['deposit_paid'] > 0) $tot .= $tr('Acompte déjà réglé', '− ' . eur($t['deposit_paid'])) . $tr($isInv ? 'Reste à payer' : 'Reste à régler', eur($t['due']), true);

    // Bandeau récapitulatif
    $recap = [['Numéro', esc($d['number'])], ['Date', esc(fr_date($d['date'], true))]];
    if ($isInv && !empty($d['due_date'])) $recap[] = ['Échéance', esc(fr_date($d['due_date'], true))];
    if (!$isInv && !empty($d['valid_until'])) $recap[] = ['Valable jusqu\'au', esc(fr_date($d['valid_until'], true))];
    $recap_html = '';
    foreach ($recap as [$k, $v]) $recap_html .= '<td style="padding:0 14px 0 0;font-size:12px;color:#777;' . $font . '">' . $k . '<br><strong style="font-size:14px;color:#2C2C2C">' . $v . '</strong></td>';

    $greet = $msg !== '' ? '<p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#2C2C2C">' . nl2br(esc($msg)) . '</p>' : '';

    $buyer = '<strong>' . esc($c['name'] ?? '') . '</strong>';
    if (!empty($c['company'])) $buyer .= '<br>' . esc($c['company']);
    if (!empty($c['address'])) $buyer .= '<br>' . nl2br(esc($c['address']));
    $seller = '<strong>' . esc($s['business_name']) . '</strong>';
    if ($s['address']) $seller .= '<br>' . nl2br(esc($s['address']));

    $notes = '';
    if (!empty($d['notes'])) $notes .= '<p style="margin:18px 0 0;font-size:13px;line-height:1.6;color:#444">' . nl2br(esc($d['notes'])) . '</p>';
    if ($rate <= 0 && $s['vat_mention']) $notes .= '<p style="margin:12px 0 0;font-size:13px;color:#444">' . esc($s['vat_mention']) . '</p>';
    if ($isInv) {
        if ($s['payment_terms']) $notes .= '<p style="margin:14px 0 0;font-size:13px;color:#444"><strong>Conditions de paiement :</strong> ' . esc($s['payment_terms']) . '</p>';
        if ($s['iban']) $notes .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:16px"><tr><td style="background:' . $cream . ';border-radius:8px;padding:14px 16px;font-size:13px;line-height:1.8;color:#2C2C2C">'
            . '<strong style="color:' . $brown . '">Paiement par virement bancaire</strong><br>'
            . ($s['account_holder'] ? 'Titulaire — ' . esc($s['account_holder']) . '<br>' : '')
            . 'IBAN — ' . esc($s['iban']) . ($s['bic'] ? '<br>BIC — ' . esc($s['bic']) : '')
            . ($s['transfer_note'] ? '<br><em>' . esc($s['transfer_note']) . '</em>' : '') . '</td></tr></table>';
    } else {
        $notes .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:16px"><tr><td style="background:' . $cream . ';border-radius:8px;padding:14px 16px;font-size:13px;line-height:1.6;color:#2C2C2C">'
            . '<strong style="color:' . $brown . '">Pour accepter ce devis</strong><br>Répondez simplement à cet email avec la mention « Bon pour accord ».</td></tr></table>';
    }

    $legal = array_filter([
        trim($s['legal_name'] . ($s['legal_form'] ? ', ' . $s['legal_form'] : '')),
        $s['siret'] ? 'SIRET ' . $s['siret'] : '', $s['rcs'], $s['vat_number'] ? 'N° TVA ' . $s['vat_number'] : '',
    ]);
    $contact = array_filter([$s['phone'] ? esc($s['phone']) : '', $s['email'] ? '<a href="mailto:' . esc($s['email']) . '" style="color:#E8D9BF;text-decoration:none">' . esc($s['email']) . '</a>' : '']);

    $pre = $label . ' ' . $d['number'] . ' · ' . number_format($t['total'], 2, ',', ' ') . ' € TTC';
    return '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc($label . ' ' . $d['number']) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f1ea;' . $font . '">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . esc($pre) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f1ea"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:100%;max-width:640px;background:#ffffff;border-radius:12px;overflow:hidden">'
        // Cadre 1 : logo + message
        . '<tr><td align="center" style="background:#ffffff;padding:26px 24px 18px;border-bottom:4px solid ' . $brown . '"><img src="https://cinnadmoun.re/img/Logo.png" alt="' . esc($s['business_name']) . '" height="80" style="display:block;height:80px;width:auto;border:0;margin:0 auto"></td></tr>'
        . ($greet !== '' ? '<tr><td style="padding:26px 32px 8px;' . $font . '">' . $greet . '</td></tr>' : '')
        . '</table><div style="height:16px;line-height:16px;font-size:0">&nbsp;</div>'
        // Cadre 2 : la facture / le devis
        . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:100%;max-width:640px;background:#ffffff;border-radius:12px;overflow:hidden">'
        . '<tr><td style="background:' . $gold . ';padding:10px 24px;text-align:center;font-size:12px;letter-spacing:3px;color:#ffffff;text-transform:uppercase;' . $font . '">' . esc($label) . ' ' . esc($d['number']) . '</td></tr>'
        // Corps
        . '<tr><td style="padding:30px 32px;' . $font . '">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $cream . ';border-radius:8px"><tr><td style="padding:14px 16px"><table role="presentation" cellpadding="0" cellspacing="0"><tr>' . $recap_html . '</tr></table></td>'
        . '<td align="right" style="padding:14px 16px;font-size:12px;color:#777;' . $font . '">Total TTC<br><strong style="font-size:20px;color:' . $brown . '">' . eur($t['total']) . '</strong></td></tr></table>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:22px"><tr>'
        . '<td valign="top" width="50%" style="font-size:13px;line-height:1.6;color:#2C2C2C;padding-right:10px"><span style="font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:' . $gold . '">Émetteur</span><br>' . $seller . '</td>'
        . '<td valign="top" width="50%" style="font-size:13px;line-height:1.6;color:#2C2C2C"><span style="font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:' . $gold . '">Client</span><br>' . $buyer . '</td></tr></table>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:24px"><tr style="background:' . $cream . '">'
        . '<th align="left" style="padding:9px 8px;font-size:12px;color:' . $brown . '">Désignation</th><th align="right" style="padding:9px 8px;font-size:12px;color:' . $brown . '">Qté</th><th align="right" style="padding:9px 8px;font-size:12px;color:' . $brown . '">Prix unit. HT</th><th align="right" style="padding:9px 8px;font-size:12px;color:' . $brown . '">Total HT</th></tr>' . $rows . '</table>'
        . '<table role="presentation" width="300" align="right" cellpadding="0" cellspacing="0" style="margin-top:14px;width:300px">' . $tot . '</table><div style="clear:both"></div>'
        . $notes
        . '</td></tr>'
        // Pied de page
        . '<tr><td align="center" style="background:' . $brown . ';padding:22px 24px;' . $font . '">'
        . '<div style="font-size:15px;font-weight:bold;color:#ffffff;margin-bottom:8px">' . esc($s['business_name']) . '</div><div style="font-size:13px;color:#E8D9BF;line-height:1.7">' . implode(' &nbsp;·&nbsp; ', $contact) . '</div>'
        . '<div style="font-size:11px;color:#c9b99a;line-height:1.6;margin-top:10px">' . ($legal ? esc(implode(' — ', $legal)) : '') . '</div>'
        . '</td></tr></table></td></tr></table></body></html>';
}

// ---------- PDF du devis / de la facture (pièce jointe de l'email) ----------
function doc_pdf(array $d): string {
    $auto = __DIR__ . '/vendor/autoload.php';
    if (!is_file($auto)) throw new RuntimeException('bibliothèque PDF absente du serveur (dossier api/vendor non déployé)');
    require_once $auto;
    // Cache des polices dans api/data (le dossier temporaire système n'est pas toujours accessible en hébergement mutualisé)
    $cache = __DIR__ . '/data/pdf-cache';
    if (!is_dir($cache)) { @mkdir($cache, 0755, true); @file_put_contents(__DIR__ . '/data/.htaccess', "Require all denied\n"); }
    $opt = new \Dompdf\Options();
    $opt->set('isRemoteEnabled', false);
    $opt->set('defaultFont', 'Helvetica');
    $opt->set('tempDir', is_writable($cache) ? $cache : sys_get_temp_dir());
    $opt->set('fontCache', is_writable($cache) ? $cache : sys_get_temp_dir());
    $opt->set('chroot', dirname(__DIR__));
    $pdf = new \Dompdf\Dompdf($opt);
    // Exactement le même document que « Voir / PDF » (doc_html), sans la barre d'impression ; logo intégré (pas de téléchargement distant)
    $html = doc_html($d, true);
    $logo = dirname(__DIR__) . '/img/Logo.png';
    if (is_file($logo)) $html = str_replace('https://cinnadmoun.re/img/Logo.png', 'data:image/png;base64,' . base64_encode(file_get_contents($logo)), $html);
    $html = str_replace('.page{max-width:780px;margin:0 auto;background:#fff;padding:40px 44px}', '@page{margin:34pt 38pt}.page{padding:0}', $html);
    $html = str_replace('background:#f4f1ea', 'background:#fff', $html);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'portrait');
    $pdf->render();
    return $pdf->output();
}
function doc_pdf_name(array $d): string { return ($d['type'] === 'invoice' ? 'Facture' : 'Devis') . '-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$d['number']) . '.pdf'; }

// ---------- Corps de l'email : message + récapitulatif + signature (le document est en pièce jointe PDF) ----------
function doc_mail_html(array $d, string $msg = ''): string {
    $s = settings(); $t = doc_totals($d, $s);
    $isInv = $d['type'] === 'invoice';
    $label = $isInv ? 'Facture' : 'Devis';
    $brown = '#6B4E2B'; $cream = '#F5F1E8'; $gold = '#8B6F47';
    $font = 'font-family:Helvetica,Arial,sans-serif;';
    $recap = [['Numéro', esc($d['number'])], ['Date', esc(fr_date($d['date'], true))]];
    if ($isInv && !empty($d['due_date'])) $recap[] = ['Échéance', esc(fr_date($d['due_date'], true))];
    if (!$isInv && !empty($d['valid_until'])) $recap[] = ['Valable jusqu\'au', esc(fr_date($d['valid_until'], true))];
    $rc = '';
    foreach ($recap as [$k, $v]) $rc .= '<td style="padding:0 16px 0 0;font-size:12px;color:#777;' . $font . '">' . $k . '<br><strong style="font-size:14px;color:#2C2C2C">' . $v . '</strong></td>';
    $greet = $msg !== '' ? '<p style="margin:0 0 20px;font-size:15px;line-height:1.7;color:#2C2C2C">' . nl2br(esc($msg)) . '</p>' : '';

    $extra = '';
    if ($isInv && $s['iban']) $extra = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:18px"><tr><td style="background:' . $cream . ';border-radius:8px;padding:14px 16px;font-size:13px;line-height:1.8;color:#2C2C2C">'
        . '<strong style="color:' . $brown . '">Paiement par virement bancaire</strong><br>'
        . ($s['account_holder'] ? 'Titulaire — ' . esc($s['account_holder']) . '<br>' : '')
        . 'IBAN — ' . esc($s['iban']) . ($s['bic'] ? '<br>BIC — ' . esc($s['bic']) : '')
        . ($s['transfer_note'] ? '<br><em>' . esc($s['transfer_note']) . '</em>' : '') . '</td></tr></table>';
    if (!$isInv) $extra = '<p style="margin:18px 0 0;font-size:13px;line-height:1.6;color:#444">Pour accepter ce devis, répondez simplement à cet email avec la mention « Bon pour accord ».</p>';

    $contact = array_filter([
        $s['phone'] ? '📞 <a href="tel:' . esc(preg_replace('/\s+/', '', $s['phone'])) . '" style="color:' . $brown . ';text-decoration:none">' . esc($s['phone']) . '</a>' : '',
        $s['email'] ? '✉️ <a href="mailto:' . esc($s['email']) . '" style="color:' . $brown . ';text-decoration:none">' . esc($s['email']) . '</a>' : '',
        '🌐 <a href="https://cinnadmoun.re" style="color:' . $brown . ';text-decoration:none">cinnadmoun.re</a>',
    ]);
    $legal = array_filter([trim($s['legal_name'] . ($s['legal_form'] ? ', ' . $s['legal_form'] : '')), $s['siret'] ? 'SIRET ' . $s['siret'] : '', $s['rcs'], $s['vat_number'] ? 'N° TVA ' . $s['vat_number'] : '']);
    $pre = $label . ' ' . $d['number'] . ' · ' . number_format($t['total'], 2, ',', ' ') . ' € TTC';

    return '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc($label . ' ' . $d['number']) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f1ea;' . $font . '"><div style="display:none;max-height:0;overflow:hidden;opacity:0">' . esc($pre) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f1ea"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden">'
        . '<tr><td align="center" style="padding:26px 24px 18px;border-bottom:4px solid ' . $brown . '"><img src="https://cinnadmoun.re/img/Logo.png" alt="' . esc($s['business_name']) . '" height="76" style="display:block;height:76px;width:auto;border:0;margin:0 auto"></td></tr>'
        . '<tr><td style="padding:28px 32px 6px;' . $font . '">' . $greet
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $cream . ';border-radius:8px"><tr><td style="padding:14px 16px"><table role="presentation" cellpadding="0" cellspacing="0"><tr>' . $rc . '</tr></table></td>'
        . '<td align="right" style="padding:14px 16px;font-size:12px;color:#777;' . $font . '">Total TTC<br><strong style="font-size:20px;color:' . $brown . '">' . eur($t['total']) . '</strong></td></tr></table>'
        . '<p style="margin:16px 0 0;font-size:13px;color:#444">📎 Votre ' . strtolower($label) . ' est jointe à cet email au format PDF.</p>' . $extra . '</td></tr>'
        // Signature
        . '<tr><td style="padding:22px 32px 28px;' . $font . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e8e2d4"><tr><td style="padding-top:18px;font-size:14px;line-height:1.7;color:#2C2C2C">'
        . 'Cordialement,<br><strong style="color:' . $brown . ';font-size:15px">L\'équipe ' . esc($s['business_name']) . '</strong><br><span style="color:#777;font-size:13px">Service commercial &amp; relation client</span>'
        . '<div style="margin-top:10px;font-size:13px;line-height:1.9">' . implode('<br>', $contact) . '</div></td></tr></table></td></tr>'
        . '<tr><td align="center" style="background:' . $brown . ';padding:16px 20px;font-size:11px;line-height:1.6;color:#d9cbb0;' . $font . '">' . ($legal ? esc(implode(' — ', $legal)) : '') . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

// ---------- Actions ----------
try {
switch ($action) {

case 'logout':
    $_SESSION = []; session_destroy();
    json_out(200, ['ok' => true]);

// ----- Commandes -----
case 'orders':
    json_out(200, ['orders' => all_orders(), 'statuses' => ORDER_STATUSES]);

case 'order_update':
    $id = (string)($body['id'] ?? '');
    $o = order_load($id);
    if (!$o) json_out(404, ['error' => 'Commande introuvable']);
    $adm = $o['admin'] ?? [];
    if (isset($body['status'])) {
        if (!isset(ORDER_STATUSES[$body['status']])) json_out(400, ['error' => 'Statut invalide']);
        $adm['status'] = $body['status'];
    }
    if (isset($body['balancePaid'])) $adm['balancePaid'] = (bool)$body['balancePaid'];
    if (isset($body['notes'])) $adm['notes'] = mb_substr((string)$body['notes'], 0, 2000);
    $o['admin'] = $adm;
    if (!order_write($id, $o)) json_out(500, ['error' => 'Écriture impossible (droits sur api/orders ?)']);
    json_out(200, ['order' => order_summary($id, $o)]);

// Saisie manuelle d'une commande (ex. commande pro reçue par email)
case 'order_create':
    $client = find_client((string)($body['client_id'] ?? ''));
    if (!$client) json_out(400, ['error' => 'Choisissez un client du répertoire']);
    $date = (string)($body['deliveryDate'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) json_out(400, ['error' => 'Date de livraison invalide']);
    $products = []; $sub = 0;
    foreach (clean_lines($body['lines'] ?? []) as $l) {
        $t = (int)round($l['qty'] * $l['price'] * 100); $sub += $t;
        $products[] = ['name' => $l['label'], 'option' => '', 'quantity' => $l['qty'], 'unitPrice' => $l['price'], 'total' => $t / 100, 'composition' => ''];
    }
    $fee = max(0, cents($body['deliveryFee'] ?? 0));
    $total = ($sub + $fee) / 100;
    $deposit = min(max(0, cents($body['deposit'] ?? 0)), $sub + $fee) / 100;
    $order = [
        'customerInfo' => ['firstName' => $client['company'] ?: $client['name'], 'lastName' => $client['company'] ? '(' . $client['name'] . ')' : '', 'email' => $client['email'] ?? '', 'phone' => $client['phone'] ?? '',
            'address' => $client['address'] ?? '', 'zone' => 'pro', 'pickupPoint' => mb_substr(trim((string)($body['place'] ?? '')), 0, 300),
            'deliveryDate' => $date, 'message' => mb_substr(trim((string)($body['message'] ?? '')), 0, 2000)],
        'orderDetails' => ['products' => $products, 'subtotal' => $sub / 100, 'deliveryFee' => $fee / 100, 'total' => $total, 'deposit' => $deposit, 'balance' => $total - $deposit],
        'created' => date('c'), 'paid' => true, 'paidAt' => date('c'), 'depositPaid' => $deposit, 'manual' => true, 'client_id' => $client['id'],
    ];
    $oid = bin2hex(random_bytes(8));
    if (!order_write($oid, $order)) json_out(500, ['error' => 'Écriture impossible (droits sur api/orders ?)']);
    json_out(200, ['order' => order_summary($oid, $order)]);

// Rattrape les commandes payées avant la mise en place du panneau en interrogeant Stripe
case 'orders_sync':
    $count = 0; $after = '';
    for ($page = 0; $page < 10; $page++) {
        $res = stripe_request('GET', '/checkout/sessions?limit=100' . ($after ? '&starting_after=' . urlencode($after) : ''));
        foreach ($res['data'] ?? [] as $sess) {
            $after = $sess['id'];
            $oid = $sess['metadata']['order_id'] ?? '';
            if (($sess['payment_status'] ?? '') !== 'paid' || !$oid) continue;
            $o = order_load($oid);
            if (!$o || !empty($o['paid'])) continue;
            order_mark_paid($oid, $sess['id'], ($sess['amount_total'] ?? 0) / 100);
            $count++;
        }
        if (empty($res['has_more'])) break;
    }
    json_out(200, ['updated' => $count]);

// ----- Clients -----
case 'clients':
    $list = store_read('clients');
    usort($list, fn($a, $b) => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));
    json_out(200, ['clients' => $list]);

case 'client_save':
    $name = trim((string)($body['name'] ?? ''));
    if ($name === '') json_out(400, ['error' => 'Le nom est obligatoire']);
    $email = trim((string)($body['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) json_out(400, ['error' => 'Email invalide']);
    $id = (string)($body['id'] ?? ''); $saved = null; $dup = false;
    store_update('clients', function (array $list) use ($body, $name, $email, $id, &$saved, &$dup) {
        $rec = ['name' => $name, 'company' => trim((string)($body['company'] ?? '')), 'siret' => preg_replace('/\D/', '', (string)($body['siret'] ?? '')), 'email' => $email, 'phone' => trim((string)($body['phone'] ?? '')),
                'address' => trim((string)($body['address'] ?? '')), 'notes' => trim((string)($body['notes'] ?? ''))];
        foreach ($list as $c) if ($email !== '' && ($c['id'] ?? '') !== $id && mb_strtolower($c['email'] ?? '') === mb_strtolower($email)) { $dup = true; return $list; }
        if ($id !== '') {
            foreach ($list as &$c) if (($c['id'] ?? '') === $id) { $c = array_merge($c, $rec); $saved = $c; }
            unset($c);
        }
        if (!$saved) { $saved = ['id' => bin2hex(random_bytes(4)), 'created' => date('c')] + $rec; $list[] = $saved; }
        return $list;
    });
    if ($dup) json_out(409, ['error' => 'Un client avec cet email existe déjà']);
    json_out(200, ['client' => $saved]);

case 'client_delete':
    $id = (string)($body['id'] ?? '');
    foreach (store_read('documents') as $d) if (($d['client_id'] ?? '') === $id) json_out(409, ['error' => 'Ce client a des devis/factures : suppression impossible']);
    store_update('clients', fn(array $l) => array_values(array_filter($l, fn($c) => ($c['id'] ?? '') !== $id)));
    json_out(200, ['ok' => true]);

// Crée les clients à partir des commandes payées
case 'clients_import':
    $n0 = count(store_read('clients'));
    foreach (all_orders() as $o) if ($o['paid'] && $o['email']) client_upsert_from_order($o['email'], ['phone' => $o['phone']], $o['name']);
    json_out(200, ['added' => count(store_read('clients')) - $n0]);

// Recherche dans l'Annuaire des Entreprises (API publique data.gouv.fr) : SIRET, SIREN ou nom
case 'company_search':
    $q = trim((string)($_GET['q'] ?? ''));
    $digits = preg_replace('/\D/', '', $q);
    if (preg_match('/^\d{9}$|^\d{14}$/', $digits)) $q = $digits;
    if (mb_strlen($q) < 3) json_out(400, ['error' => 'Saisissez au moins 3 caractères']);
    $ch = curl_init('https://recherche-entreprises.api.gouv.fr/search?per_page=8&q=' . urlencode($q));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'cinnadmoun-site/1.0']);
    $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $res = $raw ? json_decode($raw, true) : null;
    if ($code === 429) json_out(429, ['error' => 'Annuaire saturé, réessayez dans quelques secondes']);
    if (!is_array($res) || $code >= 400) json_out(502, ['error' => 'Annuaire des entreprises indisponible']);
    $out = [];
    foreach ($res['results'] ?? [] as $r) {
        $etab = $r['siege'] ?? [];
        foreach ($r['matching_etablissements'] ?? [] as $m) if ($digits !== '' && ($m['siret'] ?? '') === $digits) $etab = $m; // SIRET précis demandé
        $out[] = [
            'name'    => $r['nom_raison_sociale'] ?: ($r['nom_complet'] ?? ''),
            'display' => $r['nom_complet'] ?? '',
            'siren'   => $r['siren'] ?? '',
            'siret'   => $etab['siret'] ?? '',
            'address' => ucwords(mb_strtolower((string)($etab['adresse'] ?? '')), " -'"),
            'active'  => ($r['etat_administratif'] ?? 'A') === 'A' && ($etab['etat_administratif'] ?? 'A') === 'A',
        ];
    }
    json_out(200, ['results' => $out]);

// ----- Devis & factures -----
case 'docs':
    $list = store_read('documents');
    $s = settings();
    foreach ($list as &$d) { $d['totals'] = doc_totals($d, $s); }
    unset($d);
    usort($list, fn($a, $b) => strcmp($b['created'] ?? '', $a['created'] ?? ''));
    json_out(200, ['docs' => $list, 'settings' => $s]);

// Pré-remplit un brouillon depuis une commande en ligne (et crée le client si besoin)
case 'doc_prefill':
    $oid = (string)($_GET['order_id'] ?? '');
    $o = order_load($oid);
    if (!$o) json_out(404, ['error' => 'Commande introuvable']);
    $sum = order_summary($oid, $o);
    $cid = $sum['client_id'] ?: ($sum['email'] ? client_upsert_from_order($sum['email'], $o['customerInfo'] ?? [], $sum['name']) : '');
    $lines = [];
    foreach ($sum['products'] as $p) {
        $label = trim(($p['name'] ?? '') . ' ' . item_label($p));
        if (!empty($p['composition'])) $label .= "\n" . str_replace('|', ' / ', $p['composition']);
        $lines[] = ['label' => $label, 'qty' => (int)($p['quantity'] ?? 1), 'price' => (float)($p['unitPrice'] ?? 0)];
    }
    if ($sum['deliveryFee'] > 0) $lines[] = ['label' => 'Frais de livraison', 'qty' => 1, 'price' => $sum['deliveryFee']];
    json_out(200, ['draft' => ['client_id' => $cid, 'lines' => $lines, 'order_id' => $oid,
        'deposit_paid' => !empty($o['paid']) ? $sum['deposit'] : 0,
        'notes' => $sum['deliveryDate'] ? ($sum['manual'] ? 'Commande' : 'Commande en ligne') . ' — livraison le ' . fr_date($sum['deliveryDate']) . ($sum['pickupPoint'] ? ' (' . $sum['pickupPoint'] . ')' : '') : 'Commande']]);

case 'doc_save':
    $s = settings();
    $type = ($body['type'] ?? '') === 'invoice' ? 'invoice' : 'quote';
    $client = find_client((string)($body['client_id'] ?? ''));
    if (!$client) json_out(400, ['error' => 'Choisissez un client du répertoire']);
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['date'] ?? '')) ? $body['date'] : date('Y-m-d');
    $lines = clean_lines($body['lines'] ?? []);
    $extra = $type === 'invoice'
        ? ['due_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['due_date'] ?? '')) ? $body['due_date'] : $date]
        : ['valid_until' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['valid_until'] ?? '')) ? $body['valid_until'] : date('Y-m-d', strtotime($date . ' +' . (int)$s['quote_validity_days'] . ' days'))];
    $fields = ['vat_rate' => (float)$s['vat_rate'], 'client_id' => $client['id'], 'client' => ['name' => $client['name'], 'company' => $client['company'] ?? '', 'siret' => $client['siret'] ?? '', 'email' => $client['email'] ?? '', 'phone' => $client['phone'] ?? '', 'address' => $client['address'] ?? ''],
               'date' => $date, 'lines' => $lines, 'discount' => cents($body['discount'] ?? 0) / 100, 'deposit_paid' => cents($body['deposit_paid'] ?? 0) / 100,
               'notes' => mb_substr((string)($body['notes'] ?? ''), 0, 2000), 'order_id' => valid_id((string)($body['order_id'] ?? ''), 16) ? $body['order_id'] : ''] + $extra;

    $id = (string)($body['id'] ?? ''); $saved = null; $err = null;
    if ($id !== '') {
        store_update('documents', function (array $list) use ($id, $fields, &$saved, &$err) {
            foreach ($list as &$d) if (($d['id'] ?? '') === $id) {
                if ($d['type'] === 'invoice') { $err = 'Une facture émise ne peut plus être modifiée (passez-la en « annulée » et créez-en une nouvelle)'; return $list; }
                if (!empty($d['converted_to'])) { $err = 'Ce devis a déjà été transformé en facture'; return $list; }
                $d = array_merge($d, $fields, ['updated' => date('c')]); $saved = $d;
            }
            return $list;
        });
        if ($err) json_out(409, ['error' => $err]);
        if (!$saved) json_out(404, ['error' => 'Document introuvable']);
    } else {
        $number = next_number($type);
        $saved = ['id' => bin2hex(random_bytes(8)), 'type' => $type, 'number' => $number, 'status' => $type === 'invoice' ? 'emise' : 'brouillon', 'created' => date('c')] + $fields;
        store_update('documents', function (array $list) use ($saved) { $list[] = $saved; return $list; });
    }
    $saved['totals'] = doc_totals($saved, $s);
    json_out(200, ['doc' => $saved]);

case 'doc_status':
    $id = (string)($body['id'] ?? ''); $st = (string)($body['status'] ?? ''); $err = null; $saved = null;
    store_update('documents', function (array $list) use ($id, $st, &$err, &$saved) {
        foreach ($list as &$d) if (($d['id'] ?? '') === $id) {
            $allowed = $d['type'] === 'invoice' ? INVOICE_STATUSES : QUOTE_STATUSES;
            if (!in_array($st, $allowed, true)) { $err = 'Statut invalide'; return $list; }
            $d['status'] = $st; $d['updated'] = date('c');
            if ($st === 'payee') $d['paid_at'] = date('Y-m-d');
            $saved = $d;
        }
        return $list;
    });
    if ($err) json_out(400, ['error' => $err]);
    if (!$saved) json_out(404, ['error' => 'Document introuvable']);
    json_out(200, ['doc' => $saved]);

case 'doc_fix_vat':   // Correction d'une erreur de taux sur une facture émise mais non payée (seul le taux change)
    $id = (string)($body['id'] ?? ''); $rate = (float)str_replace(',', '.', (string)($body['vat_rate'] ?? ''));
    if ($rate < 0 || $rate > 100) json_out(400, ['error' => 'Taux de TVA invalide']);
    $err = null; $saved = null;
    store_update('documents', function (array $list) use ($id, $rate, &$err, &$saved) {
        foreach ($list as &$d) if (($d['id'] ?? '') === $id) {
            if ($d['type'] !== 'invoice' || ($d['status'] ?? '') !== 'emise') { $err = 'Seule une facture émise et non payée peut être corrigée'; return $list; }
            $d['vat_rate_previous'] = $d['vat_rate'] ?? null; $d['vat_rate'] = $rate; $d['updated'] = date('c'); $saved = $d;
        }
        return $list;
    });
    if ($err) json_out(409, ['error' => $err]);
    if (!$saved) json_out(404, ['error' => 'Document introuvable']);
    $saved['totals'] = doc_totals($saved, settings());
    json_out(200, ['doc' => $saved]);

case 'doc_delete':
    $id = (string)($body['id'] ?? ''); $err = null;
    store_update('documents', function (array $list) use ($id, &$err) {
        foreach ($list as $d) if (($d['id'] ?? '') === $id) {
            if ($d['type'] === 'invoice') { $err = 'Une facture ne peut pas être supprimée (obligation de numérotation continue). Passez-la en « annulée ».'; return $list; }
            if (!empty($d['converted_to'])) { $err = 'Ce devis est lié à une facture'; return $list; }
        }
        return array_values(array_filter($list, fn($d) => ($d['id'] ?? '') !== $id));
    });
    if ($err) json_out(409, ['error' => $err]);
    json_out(200, ['ok' => true]);

// Transforme un devis en facture (reprend les lignes, la remise et l'acompte)
case 'doc_convert':
    $id = (string)($body['id'] ?? '');
    $q = find_doc($id);
    if (!$q || $q['type'] !== 'quote') json_out(404, ['error' => 'Devis introuvable']);
    if (!empty($q['converted_to'])) json_out(409, ['error' => 'Ce devis a déjà été transformé en facture']);
    $s = settings(); $today = date('Y-m-d');
    $inv = ['id' => bin2hex(random_bytes(8)), 'type' => 'invoice', 'number' => next_number('invoice'), 'status' => 'emise', 'created' => date('c'), 'vat_rate' => (float)$s['vat_rate'],
            'client_id' => $q['client_id'], 'client' => $q['client'], 'date' => $today, 'due_date' => $today, 'lines' => $q['lines'],
            'discount' => $q['discount'] ?? 0, 'deposit_paid' => $q['deposit_paid'] ?? 0, 'notes' => $q['notes'] ?? '', 'order_id' => $q['order_id'] ?? '', 'from_quote' => $q['number'], 'ref_number' => $q['number']];
    store_update('documents', function (array $list) use ($id, $inv) {
        foreach ($list as &$d) if (($d['id'] ?? '') === $id) { $d['converted_to'] = $inv['number']; $d['status'] = 'accepte'; }
        $list[] = $inv; return $list;
    });
    $inv['totals'] = doc_totals($inv, $s);
    json_out(200, ['doc' => $inv]);

case 'doc_view':
    $d = find_doc((string)($_GET['id'] ?? ''));
    if (!$d) { http_response_code(404); exit('Document introuvable'); }
    if (isset($_GET['pdf'])) {   // ?pdf=1 : téléchargement du PDF tel qu'il est joint à l'email
        try { $out = doc_pdf($d); } catch (Throwable $e) { http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); exit('Impossible de générer le PDF : ' . $e->getMessage()); }
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="' . doc_pdf_name($d) . '"'); header('Content-Length: ' . strlen($out));
        echo $out; exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    echo isset($_GET['email']) ? doc_mail_html($d, trim((string)($_GET['msg'] ?? ''))) : doc_html($d);   // ?email=1 : aperçu du corps de l'email
    exit;

case 'doc_send':
    $d = find_doc((string)($body['id'] ?? ''));
    if (!$d) json_out(404, ['error' => 'Document introuvable']);
    $to = trim((string)($body['to'] ?? ($d['client']['email'] ?? '')));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) json_out(400, ['error' => 'Adresse email invalide ou manquante sur la fiche client']);
    $label = $d['type'] === 'invoice' ? 'Facture' : 'Devis';
    $msg = trim((string)($body['message'] ?? ''));
    $html = doc_mail_html($d, $msg);
    try { $pdf = doc_pdf($d); } catch (Throwable $e) { app_log('PDF ECHEC ' . $e->getMessage()); json_out(500, ['error' => 'Impossible de générer le PDF : ' . $e->getMessage()]); }
    $att = [['filename' => doc_pdf_name($d), 'content' => base64_encode($pdf)]];
    // Copie cachée (Cci) à l'adresse de l'entreprise à chaque envoi
    $copy = filter_var(settings()['email'], FILTER_VALIDATE_EMAIL) ? settings()['email'] : (string)(cfg()['merchant_email'] ?? '');
    if (!send_mail($to, "$label {$d['number']} - " . settings()['business_name'], $html, $copy, $att)) json_out(502, ['error' => 'Envoi impossible (voir api/logs/app.log)']);
    app_log("ADMIN {$d['number']} envoyé à $to");
    store_update('documents', function (array $list) use ($d) {
        foreach ($list as &$x) if ($x['id'] === $d['id']) { $x['sent_at'] = date('c'); if ($x['type'] === 'quote' && $x['status'] === 'brouillon') $x['status'] = 'envoye'; }
        return $list;
    });
    json_out(200, ['ok' => true]);

// ----- Réglages -----
case 'settings':
    json_out(200, ['settings' => settings()]);

case 'settings_save':
    $cur = settings(); $new = $cur;
    foreach (array_keys($cur) as $k) if (array_key_exists($k, $body)) $new[$k] = in_array($k, ['vat_rate', 'quote_validity_days'], true) ? (float)str_replace(',', '.', (string)$body[$k]) : trim((string)$body[$k]);
    if ($new['vat_rate'] < 0 || $new['vat_rate'] > 100) json_out(400, ['error' => 'Taux de TVA invalide']);
    store_update('settings', fn() => $new);
    json_out(200, ['settings' => $new]);

default:
    json_out(404, ['error' => 'Action inconnue']);
}
} catch (Throwable $e) {
    app_log('ADMIN ERREUR ' . $action . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    json_out(500, ['error' => 'Erreur serveur : ' . $e->getMessage()]);
}
