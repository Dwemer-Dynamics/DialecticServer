<?php

// DIALECTIC Database tools for this server's own database: list and reset
// database version entries. Full backups and restores stay in the Distro
// Database Manager on the dashboard.

require_once(__DIR__ . DIRECTORY_SEPARATOR . "profile_loader.php");
require_once(dirname(__DIR__) . DIRECTORY_SEPARATOR . "lib" . DIRECTORY_SEPARATOR . "db_connection_settings.php");

if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['dbm_csrf'])) $_SESSION['dbm_csrf'] = bin2hex(random_bytes(32));
$csrfToken = (string)$_SESSION['dbm_csrf'];

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Finds the name and version columns, because older installs used different column names.
function getPgVersioningColumns($connection): array
{
    $columns = ['table' => '', 'version' => ''];
    $result = @pg_query($connection, "SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='database_versioning'");
    if (!$result) {
        return $columns;
    }

    $available = [];
    while ($row = @pg_fetch_assoc($result)) {
        $columnName = strtolower(trim(strval($row['column_name'] ?? '')));
        if ($columnName !== '') {
            $available[] = $columnName;
        }
    }
    @pg_free_result($result);

    if (in_array('tablename', $available, true)) {
        $columns['table'] = 'tablename';
    } elseif (in_array('table_name', $available, true)) {
        $columns['table'] = 'table_name';
    }

    if (in_array('version', $available, true)) {
        $columns['version'] = 'version';
    } elseif (in_array('patch_version', $available, true)) {
        $columns['version'] = 'patch_version';
    }

    return $columns;
}

// Version format: YYYYMMDDNNN (for example 20251207001).
function formatVersionDate($version): string
{
    $str = (string)$version;
    if (strlen($str) >= 8) {
        $revision = strlen($str) > 8 ? substr($str, 8) : '001';
        return substr($str, 0, 4) . '-' . substr($str, 4, 2) . '-' . substr($str, 6, 2) . " (rev {$revision})";
    }
    return $str;
}

$conn = @pg_connect(dialecticPgConnectionString(dialecticDbConnectionSettings('dialectic')));
$columns = $conn ? getPgVersioningColumns($conn) : ['table' => '', 'version' => ''];

// Reads every version entry; the reset handlers also use it to validate table names.
$versionEntries = [];
$loadError = '';
if (!$conn) {
    $loadError = 'Could not connect to the DIALECTIC database.';
} elseif ($columns['table'] !== '') {
    $versionSelect = $columns['version'] !== '' ? "{$columns['version']}::text" : "''::text";
    $result = @pg_query($conn, "SELECT {$columns['table']} AS tablename, {$versionSelect} AS version FROM public.database_versioning ORDER BY {$columns['table']} ASC");
    if ($result) {
        $versionEntries = pg_fetch_all($result) ?: [];
        @pg_free_result($result);
    } else {
        $loadError = trim(strval(@pg_last_error($conn))) ?: 'Could not read the version table.';
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = strval($_POST['action'] ?? '');
    try {
        if (!hash_equals($csrfToken, strval($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('Your session expired. Reload the page and try again.');
        }
        if (!$conn || $columns['table'] === '') {
            throw new RuntimeException('The DIALECTIC database_versioning table is unavailable.');
        }

        if ($action === 'reset_db_version') {
            $tablename = strval($_POST['tablename'] ?? '');
            if (!in_array($tablename, array_column($versionEntries, 'tablename'), true)) {
                throw new RuntimeException('Unknown version entry.');
            }
            $deleteResult = @pg_query_params($conn, "DELETE FROM public.database_versioning WHERE {$columns['table']} = $1", [$tablename]);
            if (!$deleteResult) {
                throw new RuntimeException(trim(strval(@pg_last_error($conn))) ?: 'Could not reset the version entry.');
            }
            $message = '<p><strong>Version entry reset:</strong> ' . h($tablename) . '</p>'
                . '<p>The update applies on the next DIALECTIC restart.</p>';
        } elseif ($action === 'reset_all_db_versions') {
            $deleteResult = @pg_query($conn, "DELETE FROM public.database_versioning");
            if (!$deleteResult) {
                throw new RuntimeException(trim(strval(@pg_last_error($conn))) ?: 'Could not reset the version entries.');
            }
            $message = '<p><strong>All version entries reset.</strong> Removed ' . (int)pg_affected_rows($deleteResult) . ' entries.</p>'
                . '<p>The updates apply on the next DIALECTIC restart.</p>';
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $e) {
        $message = '<p><strong>Error:</strong> ' . h($e->getMessage()) . '</p>';
    }

    $_SESSION['dbm_flash_message'] = $message;
    header('Location: ' . strval($_SERVER['REQUEST_URI'] ?? 'database_manager.php'), true, 303);
    exit;
}

$message = strval($_SESSION['dbm_flash_message'] ?? '');
unset($_SESSION['dbm_flash_message']);

$scriptPath = strval($_SERVER['SCRIPT_NAME'] ?? '');
$uiPos = strpos($scriptPath, '/ui/');
$webRoot = rtrim($uiPos !== false ? substr($scriptPath, 0, $uiPos) : '', '/');
$distroPrefix = preg_replace('#/[^/]+$#', '', $webRoot) ?? '';
$isEmbed = isset($_GET['embed']) && $_GET['embed'] == '1';
$TITLE = 'DIALECTIC - Database';

ob_start();
include(__DIR__ . DIRECTORY_SEPARATOR . "tmpl" . DIRECTORY_SEPARATOR . "head.html");
?><link rel="stylesheet" href="<?php echo $webRoot; ?>/ui/css/main.css"><?php
if (!$isEmbed) {
    include(__DIR__ . DIRECTORY_SEPARATOR . "tmpl" . DIRECTORY_SEPARATOR . "navbar.php");
}
?><style>
.dbm { padding: <?php echo $isEmbed ? '16px' : '80px'; ?> 16px 24px; max-width: 1100px; }
.dbm h1 { margin: 0 0 6px; color: var(--dialectic-accent); font-size: 1.6rem; }
.dbm h2 { margin: 0; font-size: 1.15rem; }
.dbm p, .dbm li { color: var(--dialectic-text-muted); line-height: 1.5; }
.dbm a { color: var(--dialectic-accent); }
.dbm-card { margin: 14px 0; padding: 14px; background: var(--dialectic-surface-1); border: 1px solid var(--dialectic-border); border-radius: var(--dialectic-radius-sm); }
.dbm-flash { margin: 12px 0; padding: 10px 14px; border-left: 3px solid var(--dialectic-accent); background: var(--dialectic-surface-2); border-radius: var(--dialectic-radius-sm); }
.dbm-flash p { margin: 2px 0; color: var(--dialectic-text); }
.dbm-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; margin-bottom: 10px; }
.dbm-table-wrap { max-height: 60vh; overflow: auto; border: 1px solid var(--dialectic-border-soft); border-radius: var(--dialectic-radius-sm); }
.dbm table { width: 100%; border-collapse: collapse; }
.dbm th, .dbm td { padding: 6px 10px; border-bottom: 1px solid var(--dialectic-border-soft); text-align: left; }
.dbm th { position: sticky; top: 0; background: var(--dialectic-surface-2); }
.dbm td.dbm-name { font-family: Consolas, 'Courier New', monospace; font-size: 13px; overflow-wrap: anywhere; }
.dbm td.dbm-version { font-size: 12px; color: var(--dialectic-text-muted); }
.dbm form { margin: 0; }
.dbm .button { margin: 0; }
.dbm .dbm-reset { padding: 4px 12px; font-size: 12px; background-color: #b8620f; }
.dbm .dbm-reset-all { background-color: var(--dialectic-danger-dark); }
</style><main class="dbm">
<h1>DIALECTIC Database</h1>
<p>Tools for the DIALECTIC database only.</p>
<?php if ($message !== ''): ?><div class="dbm-flash" role="status"><?php echo $message; ?></div><?php endif; ?>

<section class="dbm-card">
 <div class="dbm-row">
  <h2>Database Versioning Manager<?php echo $versionEntries ? ' (' . count($versionEntries) . ' entries)' : ''; ?></h2>
  <?php if ($versionEntries): ?>
  <form method="post" onsubmit="return confirm('Reset all DIALECTIC database version entries? Every update applies again on the next DIALECTIC restart.');">
   <input type="hidden" name="action" value="reset_all_db_versions">
   <input type="hidden" name="csrf_token" value="<?php echo h($csrfToken); ?>">
   <button type="submit" class="button dbm-reset-all">Reset All Versions</button>
  </form>
  <?php endif; ?>
 </div>
 <p>Each entry is a database update that has been applied. Resetting an entry makes that update apply again on the next DIALECTIC restart.</p>
 <?php if ($loadError !== ''): ?>
  <p role="alert"><strong>Error:</strong> <?php echo h($loadError); ?></p>
 <?php elseif (!$versionEntries): ?>
  <p>No version entries found. The database_versioning table is empty or does not exist.</p>
 <?php else: ?>
 <div class="dbm-table-wrap">
  <table>
   <thead><tr><th>Table/Feature Name</th><th>Version</th><th style="width: 100px;">Action</th></tr></thead>
   <tbody>
   <?php foreach ($versionEntries as $entry): $name = strval($entry['tablename'] ?? ''); ?>
    <tr>
     <td class="dbm-name"><?php echo h($name); ?></td>
     <td class="dbm-version"><?php echo h(formatVersionDate($entry['version'] ?? '')); ?></td>
     <td>
      <form method="post" onsubmit="return confirm(<?php echo h(json_encode('Reset the version entry for ' . $name . '? It applies again on the next DIALECTIC restart.')); ?>);">
       <input type="hidden" name="action" value="reset_db_version">
       <input type="hidden" name="csrf_token" value="<?php echo h($csrfToken); ?>">
       <input type="hidden" name="tablename" value="<?php echo h($name); ?>">
       <button type="submit" class="button dbm-reset">Reset</button>
      </form>
     </td>
    </tr>
   <?php endforeach; ?>
   </tbody>
  </table>
 </div>
 <?php endif; ?>
</section>

<section class="dbm-card">
 <h2>Advanced tools</h2>
 <p><a class="button" href="<?php echo h($distroPrefix); ?>/pgAdmin/" target="_blank" rel="noopener">Open pgAdmin</a></p>
 <p>For full database backups, restores and maintenance, use the <a href="<?php echo h($distroPrefix); ?>/Dwemer-Dashboard/data_manager.php" target="_top">Distro Database Manager</a>.</p>
</section>
</main></body></html>
<?php
$buffer = (string)ob_get_clean();
echo preg_replace('/(<title>)(.*?)(<\/title>)/i', '$1' . $TITLE . '$3', $buffer, 1);
