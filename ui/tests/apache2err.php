<?php
declare(strict_types=1);

// DIALECTIC Server Logs. Shows this server's own log/ files with the same
// viewer the Distro dashboard used. Paths are fixed on the server; the browser
// never supplies a filesystem path.

error_reporting(E_ERROR);

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function sanitizeId(string $value): string
{
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9_]+/', '_', $value) ?? $value;
    $value = trim($value, '_');
    return $value === '' ? 'log' : $value;
}

// Returns the path with both slash styles so a fixed path resolves on Windows and Linux.
function candidateVariants(string $path): array
{
    $variants = [trim($path)];
    if (DIRECTORY_SEPARATOR === '\\') {
        $variants[] = str_replace('/', '\\', $path);
    } else {
        $variants[] = str_replace('\\', '/', $path);
    }
    $variants = array_values(array_unique(array_filter($variants, static fn($item) => trim((string)$item) !== '')));
    return $variants;
}

function resolveExistingPath(array $candidates): string
{
    foreach ($candidates as $candidate) {
        foreach (candidateVariants((string)$candidate) as $variant) {
            if (is_file($variant)) {
                return $variant;
            }
        }
    }
    return '';
}

// Joins the fixed log directory with the accepted file names for one log source.
function buildFileCandidates(array $directories, array $filenames): array
{
    $candidates = [];
    foreach ($directories as $dir) {
        $dirValue = trim((string)$dir);
        if ($dirValue === '') {
            continue;
        }
        $normalizedDir = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dirValue), DIRECTORY_SEPARATOR);
        foreach ($filenames as $filename) {
            $fileValue = trim((string)$filename);
            if ($fileValue === '') {
                continue;
            }
            $normalizedFile = ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $fileValue), DIRECTORY_SEPARATOR);
            $candidates[] = $normalizedDir . DIRECTORY_SEPARATOR . $normalizedFile;
        }
    }

    return array_values(array_unique(array_filter($candidates, static fn($item) => trim((string)$item) !== '')));
}

// Reads the last N lines from the end of a file without loading the whole log.
function tailFile(string $filepath, int $lines = 6000): array
{
    if (!is_file($filepath) || !is_readable($filepath)) {
        return [];
    }

    $file = @fopen($filepath, 'r');
    if (!$file) {
        return [];
    }

    $bufferSize = 4096;
    $output = [];
    $chunk = '';

    fseek($file, 0, SEEK_END);
    $position = ftell($file);
    if ($position === false) {
        fclose($file);
        return [];
    }

    while ($position > 0 && count($output) < $lines) {
        $readLength = min($position, $bufferSize);
        $position -= $readLength;
        fseek($file, $position);
        $chunk = fread($file, $readLength) . $chunk;

        while (($newlinePos = strrpos($chunk, "\n")) !== false && count($output) < $lines) {
            $line = rtrim(substr($chunk, $newlinePos + 1), "\r\n");
            array_unshift($output, $line);
            $chunk = substr($chunk, 0, $newlinePos);
        }
    }

    $chunk = rtrim($chunk, "\r\n");
    if ($chunk !== '' && count($output) < $lines) {
        array_unshift($output, $chunk);
    }

    fclose($file);
    return $output;
}

function normalizeLogLevel(string $value): string
{
    $level = strtolower(trim($value));
    if ($level === '') {
        return '';
    }

    $map = [
        'warning' => 'warn',
        'warn' => 'warn',
        'notice' => 'info',
        'information' => 'info',
        'info' => 'info',
        'debug' => 'debug',
        'trace' => 'trace',
        'critical' => 'error',
        'crit' => 'error',
        'fatal' => 'error',
        'alert' => 'error',
        'emerg' => 'error',
        'emergency' => 'error',
        'error' => 'error',
    ];

    return $map[$level] ?? '';
}

function isStandaloneLevelToken(string $value): bool
{
    return preg_match('/^(TRACE|DEBUG|INFO|WARN(?:ING)?|ERROR|CRIT(?:ICAL)?|FATAL)$/i', trim($value)) === 1;
}

function normalizePhpSeverity(string $value): string
{
    $severity = strtolower(trim($value));
    if ($severity === '') {
        return '';
    }
    if (str_contains($severity, 'fatal') || str_contains($severity, 'parse') || str_contains($severity, 'error')) {
        return 'error';
    }
    if (str_contains($severity, 'warning') || str_contains($severity, 'deprecated')) {
        return 'warn';
    }
    if (str_contains($severity, 'notice') || str_contains($severity, 'strict')) {
        return 'info';
    }
    return normalizeLogLevel($severity);
}

// Recognises the first line of a log entry (DIALECTIC, PHP and timestamped formats).
function parseStructuredStartLine(string $line): ?array
{
    $timestamp = '';
    $level = '';
    $message = $line;

    if (preg_match('/^\[(.*?)\]\s+\[(TRACE|DEBUG|INFO|WARN|WARNING|ERROR)\]\s*(.*)$/i', $line, $matches) === 1) {
        $timestamp = trim($matches[1]);
        $level = normalizeLogLevel($matches[2]);
        $message = trim($matches[3]);
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (
        preg_match(
            '/^\[(\d{2}-[A-Za-z]{3}-\d{4}\s+\d{2}:\d{2}:\d{2}(?:\s+(?:UTC|Z|[+\-]\d{2}:?\d{2}|[A-Z]{2,5}))?)\]\s+PHP\s+([^:]+):\s*(.*)$/i',
            $line,
            $matches
        ) === 1
    ) {
        $timestamp = trim($matches[1]);
        $phpSeverity = trim($matches[2]);
        $level = normalizePhpSeverity($phpSeverity);
        $phpMessage = trim($matches[3]);
        $message = 'PHP ' . $phpSeverity . ':';
        if ($phpMessage !== '') {
            $message .= ' ' . $phpMessage;
        }
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message,
        ];
    }

    if (preg_match('/^\[([^\]]+)\]\s+\[([^\]]+)\](?:\s+\[[^\]]+\])?\s*(.*)$/', $line, $matches) === 1) {
        $timestamp = trim($matches[1]);
        $token = trim($matches[2]);
        $parts = explode(':', strtolower($token));
        $levelToken = trim(end($parts) ?: $token);
        $level = normalizeLogLevel($levelToken);
        $message = trim($matches[3]);
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (preg_match('/^\[([A-Za-z][^\]]*)\]\s*(.*)$/', $line, $matches) === 1) {
        $token = trim($matches[1]);
        $message = trim($matches[2]);
        $level = normalizeLogLevel($token);

        if ($level === '') {
            $message = '[' . $token . ']' . ($message !== '' ? ' ' . $message : '');
        }

        return [
            'timestamp' => '',
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (
        preg_match(
            '/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:\s*(?:UTC|Z|[+\-]\d{2}:?\d{2}|[A-Z]{2,5}))?)\s+(TRACE|DEBUG|INFO|WARN(?:ING)?|ERROR|CRIT(?:ICAL)?|FATAL)\b\s*(.*)$/i',
            $line,
            $matches
        ) === 1
    ) {
        $timestamp = trim($matches[1]);
        $level = normalizeLogLevel($matches[2]);
        $message = trim($matches[3]);
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (
        preg_match(
            '/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:\s*(?:UTC|Z|[+\-]\d{2}:?\d{2}|[A-Z]{2,5}))?)$/i',
            $line,
            $matches
        ) === 1
    ) {
        return [
            'timestamp' => trim($matches[1]),
            'level' => '',
            'message' => '',
        ];
    }

    return null;
}

// Groups raw lines into entries, folding continuation lines into the previous entry.
function parseStructuredLogEntries(array $lines): array
{
    $entries = [];

    foreach ($lines as $line) {
        $line = trim(strval($line));
        if ($line === '') {
            continue;
        }

        $startEntry = parseStructuredStartLine($line);
        if ($startEntry !== null) {
            $entries[] = $startEntry;
            continue;
        }

        $lastIndex = count($entries) - 1;
        if ($lastIndex >= 0) {
            if ($entries[$lastIndex]['level'] === '' && isStandaloneLevelToken($line)) {
                $entries[$lastIndex]['level'] = normalizeLogLevel($line);
                continue;
            }

            if ($entries[$lastIndex]['timestamp'] !== '' || $entries[$lastIndex]['level'] !== '') {
                $entries[$lastIndex]['message'] = $entries[$lastIndex]['message'] === ''
                    ? $line
                    : ($entries[$lastIndex]['message'] . "\n" . $line);
                continue;
            }
        }

        $level = '';
        if (preg_match('/\b(TRACE|DEBUG|INFO|WARN(?:ING)?|ERROR|CRIT(?:ICAL)?|FATAL)\b/i', $line, $matches) === 1) {
            $level = normalizeLogLevel($matches[1]);
        }

        $entries[] = [
            'timestamp' => '',
            'level' => $level,
            'message' => $line,
        ];
    }

    return $entries;
}

// Converts a server timestamp to ISO 8601 UTC so the browser can show local time.
function timestampToIso8601(string $timestamp): ?string
{
    $value = trim($timestamp);
    if ($value === '') {
        return null;
    }

    $timezoneName = date_default_timezone_get();
    $tz = new DateTimeZone($timezoneName !== '' ? $timezoneName : 'UTC');
    $formats = [
        'Y-m-d H:i:s.u',
        'Y-m-d H:i:s',
        'd-M-Y H:i:s T',
        'd-M-Y H:i:s',
        'Y-m-d\TH:i:s.uP',
        'Y-m-d\TH:i:sP',
        'D M d H:i:s.u Y',
        'D M d H:i:s Y',
        DateTime::RFC3339,
        DateTime::ATOM,
    ];

    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value, $tz);
        if ($dt instanceof DateTime) {
            $dt->setTimezone(new DateTimeZone('UTC'));
            return $dt->format(DateTime::ATOM);
        }
    }

    $parsed = strtotime($value);
    if ($parsed !== false) {
        $dt = new DateTime('@' . strval($parsed));
        $dt->setTimezone(new DateTimeZone('UTC'));
        return $dt->format(DateTime::ATOM);
    }

    return null;
}

function normalizeLlmNpcName(string $value): string
{
    $name = trim(strip_tags($value));
    if ($name === '') {
        return '';
    }

    $name = preg_replace('/\s+/', ' ', $name) ?? $name;
    $name = trim(stripcslashes($name), " \t\n\r\0\x0B\"',");

    if ($name === '' || strtoupper($name) === '#HERIKA_NAME#') {
        return '';
    }

    return $name;
}

function extractFirstLlmNpcMatch(string $content, array $patterns): string
{
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $content, $matches) !== 1) {
            continue;
        }

        $name = normalizeLlmNpcName(strval($matches[1] ?? ''));
        if ($name !== '') {
            return $name;
        }
    }

    return '';
}

// Finds the NPC a prompt or LLM reply belongs to, for the collapsed block title.
function extractLlmNpcName(string $content, string $mode): string
{
    $sharedPatterns = [
        '/<npc_name>\s*([^<]+?)\s*<\/npc_name>/i',
        '/\bNPC:\s*([^\r\n<]+?)\s*(?:\r?\n|$)/',
    ];

    $mode = strtolower(trim($mode));
    if ($mode === 'llm_output') {
        return extractFirstLlmNpcMatch($content, array_merge([
            "/'npc_name'\\s*=>\\s*'((?:\\\\.|[^'])+)'/",
            '/"npc_name"\s*:\s*"((?:\\\\.|[^"])*)"/',
            '/"character"\s*:\s*"((?:\\\\.|[^"])*)"/',
            "/'character'\\s*=>\\s*'((?:\\\\.|[^'])+)'/",
        ], $sharedPatterns));
    }

    return extractFirstLlmNpcMatch($content, array_merge([
        "/'npc_name'\\s*=>\\s*'((?:\\\\.|[^'])+)'/",
        '/\bDialogue turn for ([^.\r\n]+)\./i',
        '/\bYou are ([^,\r\n]+), a character in the Fallout(?:: New Vegas)? world\b/i',
    ], $sharedPatterns));
}

function buildLlmTimeValueHtml(string $timestamp): string
{
    $timestamp = trim($timestamp);
    if ($timestamp === '') {
        return '<span class="time-value">Unknown time</span>';
    }

    $iso = timestampToIso8601($timestamp);
    if ($iso !== null) {
        return '<span class="time-value" data-utc="' . h($iso) . '" data-timezone-label="UTC">' . h($timestamp) . ' UTC</span>';
    }

    return '<span class="time-value">' . h($timestamp) . '</span>';
}

function buildLlmSummaryTimeRangeHtml(string $startTime, string $endTime = ''): string
{
    $html = buildLlmTimeValueHtml($startTime);
    if (trim($endTime) !== '') {
        $html .= '<span class="time-separator">&rarr;</span>';
        $html .= buildLlmTimeValueHtml($endTime);
    }

    return $html;
}

// Splits context_sent_to_llm*.log into timestamped prompt blocks, newest first.
function parseLlmContextBlocks(array $lines): array
{
    $blocks = [];
    $currentTimestamp = '';
    $currentContentLines = [];
    $inPayload = false;

    $pushBlock = static function (string $timestamp, array $contentLines) use (&$blocks): void {
        $content = rtrim(implode("\n", $contentLines), "\r\n");
        if ($timestamp === '' || $content === '') {
            return;
        }
        $blocks[] = [
            'timestamp' => $timestamp,
            'content' => $content,
            'npc_name' => extractLlmNpcName($content, 'llm_context'),
        ];
    };

    foreach ($lines as $rawLine) {
        $line = rtrim(strval($rawLine), "\r\n");
        $trimmed = trim($line);

        if ($trimmed === '=') {
            if ($currentTimestamp === '') {
                continue;
            }
            if (!$inPayload) {
                $inPayload = true;
                continue;
            }

            $pushBlock($currentTimestamp, $currentContentLines);
            $currentTimestamp = '';
            $currentContentLines = [];
            $inPayload = false;
            continue;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+\-]\d{2}:\d{2})$/', $trimmed) === 1) {
            if ($currentTimestamp !== '' && !empty($currentContentLines)) {
                $pushBlock($currentTimestamp, $currentContentLines);
            }
            $currentTimestamp = $trimmed;
            $currentContentLines = [];
            $inPayload = false;
            continue;
        }

        if ($currentTimestamp !== '' && $inPayload) {
            $currentContentLines[] = $line;
        }
    }

    if ($currentTimestamp !== '' && !empty($currentContentLines)) {
        $pushBlock($currentTimestamp, $currentContentLines);
    }

    usort($blocks, static function (array $a, array $b): int {
        $aTime = strtotime(strval($a['timestamp'] ?? '')) ?: 0;
        $bTime = strtotime(strval($b['timestamp'] ?? '')) ?: 0;
        return $bTime <=> $aTime;
    });

    return $blocks;
}

// Splits output_from_llm*.log into START/END reply blocks, newest first.
function parseLlmOutputBlocks(array $lines): array
{
    $blocks = [];
    $currentBlock = null;
    $inBlock = false;
    $timestampPattern = '\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+\-]\d{2}:\d{2})';

    $pushBlock = static function (?array $block) use (&$blocks): void {
        if (!is_array($block)) {
            return;
        }
        $content = $block['content'] ?? [];
        if (!is_array($content) || count($content) === 0) {
            return;
        }
        $contentText = trim(implode("\n", array_map('strval', $content)), "\r\n");
        if ($contentText === '') {
            return;
        }
        $block['npc_name'] = extractLlmNpcName($contentText, 'llm_output');
        $blocks[] = $block;
    };

    foreach ($lines as $rawLine) {
        $line = rtrim(strval($rawLine), "\r\n");
        $trimmed = trim($line);
        if ($trimmed === '' || $trimmed === '==') {
            continue;
        }

        if (preg_match('/^(?:==\s+)?(' . $timestampPattern . ')\s+START\b.*$/i', $trimmed, $matches) === 1) {
            if ($inBlock) {
                $pushBlock($currentBlock);
            }
            $currentBlock = [
                'start_time' => trim($matches[1]),
                'content' => [],
            ];
            $inBlock = true;
            continue;
        }

        if (preg_match('/^(?:==\s+)?(' . $timestampPattern . ')\s+END\b.*$/i', $trimmed, $matches) === 1) {
            if ($inBlock && is_array($currentBlock)) {
                $currentBlock['end_time'] = trim($matches[1]);
                $pushBlock($currentBlock);
            }
            $currentBlock = null;
            $inBlock = false;
            continue;
        }

        if ($inBlock && is_array($currentBlock)) {
            $currentBlock['content'][] = $line;
        }
    }

    if ($inBlock) {
        $pushBlock($currentBlock);
    }

    usort($blocks, static function (array $a, array $b): int {
        $aTime = strtotime(strval($a['start_time'] ?? '')) ?: 0;
        $bTime = strtotime(strval($b['start_time'] ?? '')) ?: 0;
        return $bTime <=> $aTime;
    });

    return $blocks;
}

// Renders one log card, its filters and its expanded modal view.
function renderLogSection(array $source): void
{
    $id = sanitizeId(strval($source['id'] ?? 'log'));
    $title = strval($source['title'] ?? 'Log');
    $candidates = array_values(array_filter(array_map('strval', $source['candidates'] ?? []), static fn($item) => $item !== ''));
    $specialMode = strtolower(trim(strval($source['special'] ?? '')));
    $isLlmContextMode = $specialMode === 'llm_context';
    $isLlmOutputMode = $specialMode === 'llm_output';
    $isSpecialMode = $isLlmContextMode || $isLlmOutputMode;
    $isLlmContextFastMode = $isLlmContextMode && str_ends_with($id, 'llm_context_fast');
    $rawMode = !$isSpecialMode && !empty($source['raw']);

    $resolvedPath = resolveExistingPath($candidates);
    $displayPath = $resolvedPath !== '' ? $resolvedPath : ($candidates[0] ?? '');
    $exists = $resolvedPath !== '' && is_file($resolvedPath);
    $readable = $exists && is_readable($resolvedPath);
    $fileSize = $exists ? intval(@filesize($resolvedPath)) : 0;
    $rawLines = [];
    $entries = [];
    $contextBlocks = [];
    $outputBlocks = [];

    if ($exists && $readable) {
        $rawLines = tailFile($resolvedPath, 6000);
        if ($isLlmContextMode) {
            $contextBlocks = parseLlmContextBlocks($rawLines);
        } elseif ($isLlmOutputMode) {
            $outputBlocks = parseLlmOutputBlocks($rawLines);
        } elseif (!$rawMode) {
            $entries = parseStructuredLogEntries($rawLines);
        }

        if (!$isSpecialMode) {
            if ($rawMode) {
                $rawLines = array_reverse($rawLines);
            } else {
                $entries = array_reverse($entries);
            }
        }
    }

    echo '<section class="log-section">';
    echo '<div class="section-header">';
    echo '<h2>' . h($title) . '</h2>';
    echo '<button class="expand-button" type="button" data-source="' . h($id) . '_container" data-modal="' . h($id) . '_modal" title="Expand">';
    echo '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M7 14H5v5h5v-2H7v-3zm-2-4h2V7h3V5H5v5zm12 7h-3v2h5v-5h-2v3zM14 5v2h3v3h2V5h-5z"/></svg>';
    echo '</button>';
    echo '</div>';
    echo '<div class="source-meta">Source: <code>' . h($displayPath !== '' ? $displayPath : 'Path unresolved') . '</code></div>';
    echo '<div class="search-container">';
    echo '<input class="search-input" type="text" placeholder="Search in ' . h($title) . '..." data-target="' . h($id) . '_container">';
    echo '</div>';

    if ($isSpecialMode) {
        echo '<div class="llm-section-controls">';
        echo '<button class="filter-btn llm-section-btn" type="button" data-target="' . h($id) . '_container" data-details-action="open">Open all</button>';
        echo '<button class="filter-btn llm-section-btn" type="button" data-target="' . h($id) . '_container" data-details-action="close">Collapse all</button>';
        echo '</div>';
    }

    if (!$rawMode && !$isSpecialMode) {
        echo '<div class="log-filter-container" id="' . h($id) . '_filters">';
        echo '<div class="filter-header">Filter by Level:</div>';
        echo '<div class="filter-controls">';
        echo '<button class="filter-btn filter-btn-sm" type="button" data-action="all" data-container="' . h($id) . '">All</button>';
        echo '<button class="filter-btn filter-btn-sm" type="button" data-action="none" data-container="' . h($id) . '">None</button>';
        echo '</div>';
        foreach (['error', 'warn', 'info', 'debug', 'trace'] as $level) {
            $checked = in_array($level, ['error', 'warn'], true) ? 'checked' : '';
            echo '<label class="filter-checkbox">';
            echo '<input type="checkbox" class="level-filter" data-container="' . h($id) . '" data-level="' . h($level) . '" ' . $checked . '>';
            echo '<span class="filter-badge ' . h($level) . '-badge">' . strtoupper($level) . ' <span class="level-count" id="' . h($id . '_' . $level . '_count') . '">0</span></span>';
            echo '</label>';
        }
        echo '</div>';
    }

    echo '<div class="log-container" id="' . h($id) . '_container" data-level-filter="' . (($rawMode || $isSpecialMode) ? '0' : '1') . '">';
    if (!$exists) {
        echo '<div class="info-message">Log file does not exist yet.';
        if (count($candidates) > 0) {
            echo '<div class="checked-paths">';
            echo '<span>Checked paths:</span>';
            foreach ($candidates as $path) {
                echo '<code>' . h($path) . '</code>';
            }
            echo '</div>';
        }
        echo '</div>';
    } elseif (!$readable) {
        echo '<div class="error-message">Log file is not readable: <code>' . h($resolvedPath) . '</code></div>';
    } elseif (($isLlmContextMode ? count($contextBlocks) : ($isLlmOutputMode ? count($outputBlocks) : ($rawMode ? count($rawLines) : count($entries)))) === 0) {
        echo '<div class="info-message">Log is empty (' . h(strval($fileSize)) . ' bytes).</div>';
    } else {
        if ($isLlmContextMode) {
            foreach ($contextBlocks as $block) {
                $timestamp = trim(strval($block['timestamp'] ?? ''));
                $content = trim(strval($block['content'] ?? ''));
                $npcName = trim(strval($block['npc_name'] ?? '')) ?: 'Unknown NPC';
                if ($content === '') {
                    continue;
                }

                echo '<details class="log-entry llm-block llm-collapsible">';
                echo '<summary class="llm-summary">';
                echo '<div class="llm-summary-main' . ($isLlmContextFastMode ? ' llm-summary-main-time-only' : '') . '">';
                if ($isLlmContextFastMode) {
                    echo '<div class="llm-summary-title llm-summary-title-time">' . buildLlmSummaryTimeRangeHtml($timestamp) . '</div>';
                } else {
                    echo '<div class="llm-summary-title">' . h($npcName) . '</div>';
                    echo '<div class="llm-summary-subtitle">' . buildLlmSummaryTimeRangeHtml($timestamp) . '</div>';
                }
                echo '</div>';
                echo '<span class="llm-summary-chevron" aria-hidden="true"></span>';
                echo '</summary>';
                echo '<div class="llm-block-body">';
                echo '<div class="llm-block-tools">';
                echo '<button type="button" class="copy-llm-btn" title="Copy to clipboard" aria-label="Copy log block">';
                echo '<svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M2.5 1A1.5 1.5 0 0 0 1 2.5v8A1.5 1.5 0 0 0 2.5 12H3V2.5A1.5 1.5 0 0 1 4.5 1h-2z"/><path d="M4.5 2A1.5 1.5 0 0 0 3 3.5v10A1.5 1.5 0 0 0 4.5 15h8a1.5 1.5 0 0 0 1.5-1.5v-10A1.5 1.5 0 0 0 12.5 2h-8zm0 1h8a.5.5 0 0 1 .5.5v10a.5.5 0 0 1-.5.5h-8a.5.5 0 0 1-.5-.5v-10a.5.5 0 0 1 .5-.5z"/></svg>';
                echo '</button>';
                echo '</div>';
                echo '<div class="log-message"><pre class="llm-content llm-copy-content">' . h($content) . '</pre></div>';
                echo '</div>';
                echo '</details>';
            }
        } elseif ($isLlmOutputMode) {
            foreach ($outputBlocks as $block) {
                $startTime = trim(strval($block['start_time'] ?? ''));
                $endTime = trim(strval($block['end_time'] ?? ''));
                $contentLines = $block['content'] ?? [];
                $npcName = trim(strval($block['npc_name'] ?? '')) ?: 'Unknown NPC';
                if (!is_array($contentLines) || count($contentLines) === 0) {
                    continue;
                }
                $content = trim(implode("\n", array_map('strval', $contentLines)), "\r\n");
                if ($content === '') {
                    continue;
                }

                echo '<details class="log-entry llm-block llm-output-block llm-collapsible">';
                echo '<summary class="llm-summary">';
                echo '<div class="llm-summary-main">';
                echo '<div class="llm-summary-title">' . h($npcName) . '</div>';
                echo '<div class="llm-summary-subtitle">' . buildLlmSummaryTimeRangeHtml($startTime, $endTime) . '</div>';
                echo '</div>';
                echo '<span class="llm-summary-chevron" aria-hidden="true"></span>';
                echo '</summary>';
                echo '<div class="llm-block-body">';
                echo '<div class="llm-block-tools">';
                echo '<button type="button" class="copy-llm-btn" title="Copy to clipboard" aria-label="Copy log block">';
                echo '<svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M2.5 1A1.5 1.5 0 0 0 1 2.5v8A1.5 1.5 0 0 0 2.5 12H3V2.5A1.5 1.5 0 0 1 4.5 1h-2z"/><path d="M4.5 2A1.5 1.5 0 0 0 3 3.5v10A1.5 1.5 0 0 0 4.5 15h8a1.5 1.5 0 0 0 1.5-1.5v-10A1.5 1.5 0 0 0 12.5 2h-8zm0 1h8a.5.5 0 0 1 .5.5v10a.5.5 0 0 1-.5.5h-8a.5.5 0 0 1-.5-.5v-10a.5.5 0 0 1 .5-.5z"/></svg>';
                echo '</button>';
                echo '</div>';
                echo '<div class="log-message llm-output-message">';
                foreach ($contentLines as $line) {
                    $lineText = trim(strval($line));
                    if ($lineText === '') {
                        continue;
                    }
                    echo '<div class="llm-output-line llm-copy-content">' . h($lineText) . '</div>';
                }
                echo '</div>';
                echo '</div>';
                echo '</details>';
            }
        } elseif ($rawMode) {
            foreach ($rawLines as $line) {
                $text = strval($line);
                if ($text === '') {
                    $text = ' ';
                }
                echo '<div class="log-entry raw-entry">';
                echo '<div class="log-message raw-line">' . h($text) . '</div>';
                echo '</div>';
            }
        } else {
            foreach ($entries as $entry) {
                $timestamp = trim(strval($entry['timestamp'] ?? ''));
                $level = trim(strval($entry['level'] ?? ''));
                $message = strval($entry['message'] ?? '');

                $classes = 'log-entry';
                $levelAttr = '';
                if ($level !== '') {
                    $classes .= ' ' . $level . '-level';
                    $levelAttr = ' data-level="' . h($level) . '"';
                }

                echo '<div class="' . h($classes) . '"' . $levelAttr . '>';
                if ($timestamp !== '') {
                    $iso = timestampToIso8601($timestamp);
                    if ($iso !== null) {
                        echo '<div class="timestamp" data-utc="' . h($iso) . '" data-timezone-label="UTC">' . h($timestamp) . ' UTC</div>';
                    } else {
                        echo '<div class="timestamp">' . h($timestamp) . '</div>';
                    }
                }
                if ($level !== '') {
                    echo '<div class="log-level">' . h(strtoupper($level)) . '</div>';
                }
                echo '<div class="log-message">' . h($message) . '</div>';
                echo '</div>';
            }
        }
    }
    echo '</div>';
    echo '</section>';

    echo '<div id="' . h($id) . '_modal" class="log-modal">';
    echo '<div class="log-modal-content">';
    echo '<div class="log-modal-header">';
    echo '<h2 class="log-modal-title">' . h($title) . '</h2>';
    echo '<button class="close-modal" type="button" data-close-modal="' . h($id) . '_modal">&times;</button>';
    echo '</div>';
    echo '<div class="modal-search-container">';
    echo '<input type="text" class="modal-search-input" placeholder="Search in ' . h($title) . '..." data-target="' . h($id) . '_modal_content">';
    echo '</div>';
    echo '<div class="log-modal-body"><div id="' . h($id) . '_modal_content"></div></div>';
    echo '</div>';
    echo '</div>';
}

// Fixed sources in this server's own log/ directory; never accept a filesystem path from the browser.
$dialecticLogDirs = [dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'log'];

$dialecticLogSources = [
    [
        'id' => 'dialectic_php_error',
        'title' => 'Apache Logs (apache_error.log)',
        'candidates' => buildFileCandidates($dialecticLogDirs, ['apache_error.log', 'php_error.log']),
    ],
    [
        'id' => 'dialectic_core',
        'title' => 'DIALECTIC Server (dialectic.log)',
        'candidates' => buildFileCandidates($dialecticLogDirs, ['dialectic.log']),
    ],
    [
        'id' => 'dialectic_llm_output',
        'title' => 'LLM Output (output_from_llm.log)',
        'special' => 'llm_output',
        'candidates' => buildFileCandidates($dialecticLogDirs, ['output_from_llm.log']),
    ],
    [
        'id' => 'dialectic_llm_context',
        'title' => 'LLM Context (context_sent_to_llm.log)',
        'special' => 'llm_context',
        'candidates' => buildFileCandidates($dialecticLogDirs, ['context_sent_to_llm.log']),
    ],
    [
        'id' => 'dialectic_llm_context_fast',
        'title' => 'LLM Context Fast (context_sent_to_llm_fast.log)',
        'special' => 'llm_context',
        'candidates' => buildFileCandidates($dialecticLogDirs, ['context_sent_to_llm_fast.log']),
    ],
    [
        'id' => 'dialectic_plugin_output',
        'title' => 'Plugin Output (output_to_plugin.log)',
        'raw' => true,
        'candidates' => buildFileCandidates($dialecticLogDirs, ['output_to_plugin.log']),
    ],
    [
        'id' => 'dialectic_stt',
        'title' => 'Speech-to-Text Log (stt.log)',
        'candidates' => buildFileCandidates($dialecticLogDirs, ['stt.log']),
    ],
    [
        'id' => 'dialectic_monitor',
        'title' => 'Monitor Log (monitor.log)',
        'raw' => true,
        'candidates' => buildFileCandidates($dialecticLogDirs, ['monitor.log']),
    ],
    [
        'id' => 'dialectic_service',
        'title' => 'Service Log (service.log)',
        'raw' => true,
        'candidates' => buildFileCandidates($dialecticLogDirs, ['service.log']),
    ],
    [
        'id' => 'dialectic_debugstream',
        'title' => 'Debug Stream Log (debugStream.log)',
        'raw' => true,
        'candidates' => buildFileCandidates($dialecticLogDirs, ['debugStream.log', 'debugstream.log']),
    ],
    [
        'id' => 'dialectic_llm_output_fast',
        'title' => 'LLM Output Fast (output_from_llm_fast.log)',
        'special' => 'llm_output',
        'candidates' => buildFileCandidates($dialecticLogDirs, ['output_from_llm_fast.log']),
    ],
    [
        'id' => 'dialectic_manager',
        'title' => 'Manager Log (manager.log)',
        'raw' => true,
        'candidates' => buildFileCandidates($dialecticLogDirs, ['manager.log']),
    ],
    [
        'id' => 'dialectic_relationship_worker',
        'title' => 'Relationship Worker (relationship_worker.log)',
        'candidates' => buildFileCandidates($dialecticLogDirs, ['relationship_worker.log']),
    ],
];

// Lazy loader: the page shell renders first, then fetches the log cards from ?log_panel=dialectic.
$requestedLogPanel = strtolower(trim(strval($_GET['log_panel'] ?? '')));
if ($requestedLogPanel !== '') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    if (strtoupper(strval($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        http_response_code(405);
        echo '<div class="error-message" role="alert">Method not allowed.</div>';
        exit;
    }

    if ($requestedLogPanel !== 'dialectic') {
        http_response_code(400);
        echo '<div class="error-message" role="alert">Unknown log panel.</div>';
        exit;
    }

    foreach ($dialecticLogSources as $source) {
        renderLogSection($source);
    }
    exit;
}

header('Cache-Control: no-store, no-cache, must-revalidate');

$scriptPath = strval($_SERVER['SCRIPT_NAME'] ?? '');
$uiPos = strpos($scriptPath, '/ui/');
$webRoot = rtrim($uiPos !== false ? substr($scriptPath, 0, $uiPos) : '', '/');

$isEmbed = in_array(strtolower(trim(strval($_GET['embed'] ?? ''))), ['1', 'true', 'yes', 'on'], true);
$TITLE = 'DIALECTIC Server Logs';
$uiDir = dirname(__DIR__) . DIRECTORY_SEPARATOR;

ob_start();
include($uiDir . 'tmpl' . DIRECTORY_SEPARATOR . 'head.html');
?><link rel="stylesheet" href="<?= h($webRoot) ?>/ui/css/main.css">
<link rel="stylesheet" href="<?= h($webRoot) ?>/ui/css/server-logs.css?v=<?= (int)@filemtime($uiDir . 'css' . DIRECTORY_SEPARATOR . 'server-logs.css') ?>">
<?php
if (!$isEmbed) {
    include($uiDir . 'tmpl' . DIRECTORY_SEPARATOR . 'navbar.php');
}
?>
<main class="server-logs<?= $isEmbed ? ' server-logs-embed' : '' ?>">
    <div class="loading-overlay active" id="loadingOverlay">
        <div class="loading-content">
            <div class="loading-spinner"></div>
            <p class="loading-text">Loading logs...</p>
        </div>
    </div>

    <section class="tab-panel" id="tab-dialectic">
        <div class="title-container">
            <h1>DIALECTIC Server Logs</h1>
            <div class="toolbar-actions">
                <a class="refresh-button diagnostics-button" href="http://127.0.0.1:7135/download-diagnostics" target="diagnosticsDownloadFrame" title="Generate the DwemerDistro Launcher diagnostic report and download it through your browser">
                    <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M4 0h5.086A1.5 1.5 0 0 1 10.146.44l3.414 3.414A1.5 1.5 0 0 1 14 4.914V14a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V2a2 2 0 0 1 2-2zm5 1.5V4a.5.5 0 0 0 .5.5h2.5L9 1.5zM5 7.5h6V9H5V7.5zm0 3h6V12H5v-1.5z"/></svg>
                    <span>Download Logs</span>
                </a>
                <button class="refresh-button tab-refresh-button" type="button" title="Reload DIALECTIC logs">
                    <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 3a5 5 0 0 0-5 5H1l3.5 3.5L8 8H6a2 2 0 1 1 2 2v2a4 4 0 1 0-4-4H2a6 6 0 1 1 6 6v-2a4 4 0 0 0 0-8z"/></svg>
                    <span>Refresh Logs</span>
                </button>
                <button class="refresh-button tab-timezone-button" type="button" title="Toggle UTC/local browser time">
                    <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 3.5a.5.5 0 0 0-1 0V9a.5.5 0 0 0 .252.434l3.5 2a.5.5 0 0 0 .496-.868L8 8.71V3.5z"/><path d="M8 16A8 8 0 1 0 8 0a8 8 0 0 0 0 16zm7-8A7 7 0 1 1 1 8a7 7 0 0 1 14 0z"/></svg>
                    <span>Timezone: UTC</span>
                </button>
                <div class="toolbar-menu" data-toolbar-menu>
                    <button class="refresh-button toolbar-menu-toggle" type="button" id="toolbarMenuButton-dialectic" aria-haspopup="menu" aria-expanded="false" aria-controls="toolbarMenu-dialectic" title="More DIALECTIC log options">
                        <span>Other Logs</span>
                        <svg class="toolbar-menu-caret" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M3.5 5.5h9L8 11z"/></svg>
                    </button>
                    <div class="toolbar-menu-panel" id="toolbarMenu-dialectic" role="menu" aria-labelledby="toolbarMenuButton-dialectic" hidden>
                        <button class="toolbar-menu-item tab-download-button" type="button" role="menuitem" data-panel="tab-dialectic" data-download-prefix="dialectic">
                            <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 0a1 1 0 0 1 1 1v6h2.586l-2.293 2.293a1 1 0 0 1-1.414 0L5.586 7H8V1a1 1 0 0 1 1-1zM4 11h8a2 2 0 0 1 2 2v1a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-1a2 2 0 0 1 2-2z"/></svg>
                            <span>Download visible logs (.txt)</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="file-log-grid" data-log-grid="dialectic" aria-live="polite"></div>
    </section>

    <!-- Receives the launcher diagnostic report download so the page never navigates away. -->
    <iframe name="diagnosticsDownloadFrame" title="Launcher diagnostics download target" tabindex="-1" aria-hidden="true" hidden></iframe>
</main>
<script src="<?= h($webRoot) ?>/ui/js/server_logs.js?v=<?= (int)@filemtime($uiDir . 'js' . DIRECTORY_SEPARATOR . 'server_logs.js') ?>" data-log-panel-url="<?= h(strval($_SERVER['SCRIPT_NAME'] ?? 'apache2err.php')) ?>"></script>
</body>
</html>
<?php
$buffer = (string)ob_get_clean();
echo preg_replace('/(<title>)(.*?)(<\/title>)/i', '$1' . $TITLE . '$3', $buffer, 1);
