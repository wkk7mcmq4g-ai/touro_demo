<?php

/*
 * Emergency page: what is running in the database right now, with a button to stop one query.
 * For when the database is stuck (2026-11-07: every write waited on a lock) and there is no
 * Terminal in cPanel. phpMyAdmin shows only its own user's queries; this page connects with the
 * app's database user (DB_USERNAME in .env), so it sees and may stop the app's own queries.
 *
 * Off unless DB_STATUS_TOKEN (at least 16 characters) is set in the server's .env. Open it as
 * https://<site>/dbstatus.php?token=<DB_STATUS_TOKEN>. Remove the line from .env afterwards.
 * It does not load Laravel, so it works even when the app cannot start.
 */

$root = dirname(__DIR__);

function dbs_env(string $file, string $key): string
{
    foreach (is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES) : [] as $line) {
        if (preg_match('/^\s*'.preg_quote($key, '/').'\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s#]*))/', $line, $m)) {
            return $m[1] !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
        }
    }

    return '';
}

function dbs_h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$env = $root.'/.env';
$token = dbs_env($env, 'DB_STATUS_TOKEN');
$given = (string) ($_REQUEST['token'] ?? '');

if (strlen($token) < 16 || ! hash_equals($token, $given)) {
    http_response_code(404);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$host = dbs_env($env, 'DB_HOST') ?: '127.0.0.1';
$port = dbs_env($env, 'DB_PORT') ?: '3306';
$database = dbs_env($env, 'DB_DATABASE');
$user = dbs_env($env, 'DB_USERNAME');

$message = '';
$processes = [];
$locked = [];

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user,
        dbs_env($env, 'DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ctype_digit((string) ($_POST['kill'] ?? ''))) {
        $id = (int) $_POST['kill'];
        try {
            $pdo->exec('KILL '.$id);
            $message = "Σταμάτησε η διεργασία {$id}.";
        } catch (Throwable $e) {
            $message = "Δεν σταμάτησε η {$id}: ".$e->getMessage();
        }
    }

    $processes = $pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC);
    $locked = $pdo->query("SHOW OPEN TABLES FROM `{$database}` WHERE In_use > 0")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $message = 'Σφάλμα σύνδεσης: '.$e->getMessage();
}

usort($processes, fn ($a, $b) => (int) $b['Time'] <=> (int) $a['Time']);
$self = (int) ($pdo ?? null)?->query('SELECT CONNECTION_ID()')->fetchColumn();
?>
<!doctype html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Κατάσταση βάσης</title>
<style>
    body { font: 14px system-ui, sans-serif; margin: 16px; color: #111; background: #fff; }
    table { border-collapse: collapse; width: 100%; margin: 12px 0 24px; }
    th, td { border: 1px solid #ccc; padding: 4px 6px; text-align: left; vertical-align: top; }
    th { background: #f2f2f2; }
    td.sql { font-family: ui-monospace, monospace; font-size: 12px; max-width: 520px; word-break: break-word; }
    tr.wait td { color: #777; }
    tr.suspect td { background: #fff3cd; }
    .msg { padding: 8px 12px; background: #e7f1ff; border: 1px solid #9ec5fe; }
    button { cursor: pointer; }
</style>
</head>
<body>
<h1>Κατάσταση βάσης <?= dbs_h($database) ?></h1>
<p>Χρήστης βάσης: <b><?= dbs_h($user) ?></b>. Φαίνονται μόνο οι διεργασίες αυτού του χρήστη.
   Κίτρινες: όσες τρέχουν πάνω από 60 δευτερόλεπτα χωρίς να περιμένουν κλείδωμα — αυτές κρατάνε τη βάση.
   Γκρι: όσες απλώς περιμένουν.</p>
<?php if ($message !== '') { ?><p class="msg"><?= dbs_h($message) ?></p><?php } ?>

<h2>Διεργασίες (<?= count($processes) ?>)</h2>
<table>
    <tr><th>Id</th><th>User</th><th>Time (s)</th><th>Command</th><th>State</th><th>Info</th><th></th></tr>
    <?php foreach ($processes as $p) {
        $waiting = stripos((string) $p['State'], 'lock') !== false && stripos((string) $p['State'], 'waiting') !== false;
        $suspect = ! $waiting && (int) $p['Time'] > 60 && (int) $p['Id'] !== $self;
        ?>
        <tr class="<?= $waiting ? 'wait' : ($suspect ? 'suspect' : '') ?>">
            <td><?= dbs_h($p['Id']) ?></td>
            <td><?= dbs_h($p['User']) ?></td>
            <td><?= dbs_h($p['Time']) ?></td>
            <td><?= dbs_h($p['Command']) ?></td>
            <td><?= dbs_h($p['State']) ?></td>
            <td class="sql"><?= dbs_h(mb_substr((string) $p['Info'], 0, 400)) ?></td>
            <td><?php if ((int) $p['Id'] !== $self) { ?>
                <form method="post" onsubmit="return confirm('Να σταματήσει η διεργασία <?= dbs_h($p['Id']) ?>;')">
                    <input type="hidden" name="token" value="<?= dbs_h($given) ?>">
                    <input type="hidden" name="kill" value="<?= dbs_h($p['Id']) ?>">
                    <button>Σταμάτησε</button>
                </form>
            <?php } else { ?>αυτή η σελίδα<?php } ?></td>
        </tr>
    <?php } ?>
</table>

<h2>Πίνακες σε χρήση (<?= count($locked) ?>)</h2>
<table>
    <tr><th>Table</th><th>In_use</th><th>Name_locked</th></tr>
    <?php foreach ($locked as $t) { ?>
        <tr><td><?= dbs_h($t['Table']) ?></td><td><?= dbs_h($t['In_use']) ?></td><td><?= dbs_h($t['Name_locked']) ?></td></tr>
    <?php } ?>
</table>
<p><a href="?token=<?= dbs_h(urlencode($given)) ?>">Ανανέωση</a></p>
</body>
</html>
