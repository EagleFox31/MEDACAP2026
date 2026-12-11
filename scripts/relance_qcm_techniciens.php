<?php
require_once __DIR__ . '/../core/medacap_config.php';
/**
 * Rappel ponctuel aux managers dont des techniciens n'ont pas fini leur QCM / auto-évaluation (détail par technicien).
 *   php scripts/relance_qcm_techniciens.php                    simulation (liste en console)
 *   php scripts/relance_qcm_techniciens.php --test=a@cfao.com  envoie le mail du premier manager à a@cfao.com
 *   php scripts/relance_qcm_techniciens.php --apply            envoi réel (une fois par manager et par jour)
 *   --manager=<email>                                          un seul manager ; --url=http://10.68.0.15:8010/
 */
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/includes/campagne_cameroun.php';

use MongoDB\Client;
use MongoDB\BSON\UTCDateTime;

const QCM_CC = ['aetolo-ext@cfao.com', 'jakaa-ext@cfao.com'];

$opts = getopt('', ['test:', 'apply', 'url:', 'manager:']);
$testTo = isset($opts['test']) ? trim((string) $opts['test']) : '';
$apply = isset($opts['apply']);
$want = isset($opts['manager']) ? strtolower(trim((string) $opts['manager'])) : '';
if ($testTo !== '' && $apply) {
    fwrite(STDERR, "[ERREUR] --test et --apply sont exclusifs\n");
    exit(1);
}
$url = isset($opts['url']) ? rtrim((string) $opts['url'], '/') . '/' : medacapPublicUrl();
$db = (new Client(medacapMongoUri('mongodb://localhost:27017')))->academy;
$now = new DateTimeImmutable('now', new DateTimeZone(CAMPAIGN_TZ));
$campaign = 'qcm-technicien-' . $now->format('Y-m-d');

/* Par manager : techniciens avec un test à passer et ce qui leur manque (QCM = Factuel, auto-évaluation = Declaratif) */
$todo = [];
foreach (campagneLoadList($db, false) as $mid => $e) {
    $email = trim((string) ($e['m']['email'] ?? ''));
    if ($email === '' || ($want !== '' && $want !== strtolower($email))) {
        continue;
    }
    foreach ($e['rows'] as $tid => $r) {
        if (!$r['tech']) {
            continue;
        }
        $miss = [];
        foreach ($db->allocations->find(['user' => new MongoDB\BSON\ObjectId($tid), 'type' => ['$in' => ['Factuel', 'Declaratif']], 'activeTest' => ['$ne' => false], 'active' => ['$ne' => true]]) as $a) {
            $miss[] = ($a['type'] === 'Factuel' ? 'QCM ' : 'Auto-évaluation ') . ($a['level'] ?? '');
        }
        sort($miss);
        $todo[$mid]['m'] = $e['m'];
        $todo[$mid]['email'] = $email;
        $todo[$mid]['rows'][] = ['name' => $r['name'], 'miss' => implode(', ', $miss)];
    }
}
foreach ($todo as $t) {
    echo $t['email'] . "\n";
    foreach ($t['rows'] as $r) {
        echo '  ' . $r['name'] . ' : ' . $r['miss'] . "\n";
    }
}
echo "\nManagers : " . count($todo) . ", copie : " . implode(', ', QCM_CC) . "\n";
if (!$todo || (!$apply && $testTo === '')) {
    echo "[SIMULATION] Aucun envoi. --test=<adresse> pour un essai, --apply pour envoyer.\n";
    exit(0);
}

function buildQcmMail($t, $url, $now)
{
    $td = 'padding:6px 8px;border-bottom:1px solid #E5E7EB;font-size:14px;';
    $table = '<table cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;margin:8px 0 12px;">'
        . '<tr style="background:#F4F6F8;text-align:left;"><th style="' . $td . '">Technicien</th><th style="' . $td . '">Reste à passer</th></tr>';
    foreach ($t['rows'] as $r) {
        $table .= '<tr><td style="' . $td . '">' . h($r['name']) . '</td><td style="' . $td . 'color:#B45309;font-weight:700;">' . h($r['miss']) . '</td></tr>';
    }
    $table .= '</table>';
    $n = count($t['rows']);
    $message = '<p>' . ($n === 1 ? 'Un technicien de votre équipe n\'a pas encore terminé ses tests dans MEDACAP :' : $n . ' techniciens de votre équipe n\'ont pas encore terminé leurs tests dans MEDACAP :') . '</p>' . $table
        . '<p>Il s\'agit des tests <b>que le technicien passe lui-même</b>, depuis son propre compte (menu « Tests à passer »). '
        . 'Ils sont distincts de <b>votre évaluation</b> dans « Liste des collaborateurs à évaluer » : même si elle est marquée « Terminé », le technicien doit encore passer ses tests.</p>'
        . '<ul style="padding-left:20px;margin:0 0 8px;line-height:1.6;"><li><b>QCM</b> : le test de connaissances du niveau.</li>'
        . '<li><b>Auto-évaluation</b> : le questionnaire de maîtrise des tâches du niveau.</li></ul>'
        . '<p>Merci de demander à ces techniciens de se connecter et de terminer leurs tests. Les résultats ne peuvent être transmis qu\'une fois tous les tests terminés.</p>'
        . '<p style="margin-top:18px;">Adresse de MEDACAP, depuis un poste du réseau CFAO : <b>' . h(preg_replace('#^https?://#', '', rtrim($url, '/'))) . '</b></p>'
        . '<p>En cas de difficulté, répondez simplement à ce mail.</p>';
    return [
        'MEDACAP - ' . $n . ' technicien(s) n\'ont pas terminé leurs tests',
        generateEmailTemplate([
            'lang' => 'fr', 'companyName' => 'MEDACAP', 'companyTagline' => 'CFAO Mobility Academy',
            'teamName' => TEAM_NAME, 'supportEmail' => SUPER_ADMIN_EMAIL,
            'userName' => managerGreeting($t['m'], false), 'title' => 'Tests de vos techniciens à terminer',
            'message' => $message, 'width' => CAMPAIGN_MAIL_WIDTH,
        ]),
    ];
}

$failed = 0;
foreach ($todo as $mid => $t) {
    list($subject, $html) = buildQcmMail($t, $url, $now);
    if ($testTo !== '') {
        $ok = sendCampaignMail($testTo, '[TEST] ' . $subject, $html);
        echo 'Test (' . $t['email'] . ") envoyé à $testTo : " . ($ok ? 'OK' : 'ÉCHEC') . "\n";
        exit($ok ? 0 : 1);
    }
    if ($db->mail_campaigns->findOne(['campaign' => $campaign, 'userId' => $t['m']['_id'], 'ok' => true])) {
        echo '[DÉJÀ ENVOYÉ] ' . $t['email'] . "\n";
        continue;
    }
    $ok = sendCampaignMail($t['email'], $subject, $html, QCM_CC);
    $db->mail_campaigns->insertOne(['campaign' => $campaign, 'userId' => $t['m']['_id'], 'email' => $t['email'], 'cc' => QCM_CC, 'ok' => $ok, 'pendingTechs' => count($t['rows']), 'sentAt' => new UTCDateTime()]);
    echo ($ok ? '[OK]    ' : '[ÉCHEC] ') . $t['email'] . "\n";
    $failed += $ok ? 0 : 1;
}
exit($failed > 0 ? 1 : 0);
