<?php
/**
 * STOBE Server Logs.
 * Read-only viewer for this server's own log/ directory. Log files are fixed
 * server-side; the browser never supplies a filesystem path.
 */
declare(strict_types=1);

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

// Reads the last $lines lines without loading the whole file into memory.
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

// Recognises the first line of a log entry (server, PHP or Apache formats).
function parseStructuredStartLine(string $line): ?array
{
    if (preg_match('/^\[(.*?)\]\s+\[(TRACE|DEBUG|INFO|WARN|WARNING|ERROR)\]\s*(.*)$/i', $line, $matches) === 1) {
        $message = trim($matches[3]);
        return [
            'timestamp' => trim($matches[1]),
            'level' => normalizeLogLevel($matches[2]),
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
        $phpSeverity = trim($matches[2]);
        $phpMessage = trim($matches[3]);
        $message = 'PHP ' . $phpSeverity . ':';
        if ($phpMessage !== '') {
            $message .= ' ' . $phpMessage;
        }
        return [
            'timestamp' => trim($matches[1]),
            'level' => normalizePhpSeverity($phpSeverity),
            'message' => $message,
        ];
    }

    if (preg_match('/^\[([^\]]+)\]\s+\[([^\]]+)\](?:\s+\[[^\]]+\])?\s*(.*)$/', $line, $matches) === 1) {
        $token = trim($matches[2]);
        $parts = explode(':', strtolower($token));
        $levelToken = trim(end($parts) ?: $token);
        $message = trim($matches[3]);
        return [
            'timestamp' => trim($matches[1]),
            'level' => normalizeLogLevel($levelToken),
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
        $message = trim($matches[3]);
        return [
            'timestamp' => trim($matches[1]),
            'level' => normalizeLogLevel($matches[2]),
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
    return trim(stripcslashes($name), " \t\n\r\0\x0B\"',");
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

// Finds the NPC an LLM context or output block belongs to, for the block summary.
function extractLlmNpcName(string $content, string $mode): string
{
    $patterns = [
        "/'npc_name'\\s*=>\\s*'((?:\\\\.|[^'])+)'/",
        '/<npc_name>\s*([^<]+?)\s*<\/npc_name>/i',
        '/\bNPC:\s*([^\r\n<]+?)\s*(?:\r?\n|$)/',
    ];
    if ($mode === 'llm_output') {
        $patterns[] = '/"npc_name"\s*:\s*"((?:\\\\.|[^"])*)"/';
        $patterns[] = '/"character"\s*:\s*"((?:\\\\.|[^"])*)"/';
        $patterns[] = "/'character'\\s*=>\\s*'((?:\\\\.|[^'])+)'/";
    } else {
        $patterns[] = '/\bDialogue turn for ([^.\r\n]+)\./i';
    }

    return extractFirstLlmNpcMatch($content, $patterns);
}

function buildLlmTimeValueHtml(string $timestamp): string
{
    $timestamp = trim($timestamp);
    if ($timestamp === '') {
        return '<span class="time-value">Unknown time</span>';
    }

    $iso = timestampToIso8601($timestamp);
    if ($iso !== null) {
        return '<span class="time-value" data-utc="' . h($iso) . '">' . h($timestamp) . ' UTC</span>';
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

// Splits context_sent_to_llm logs ("<timestamp>\n=\n<payload>\n=") into newest-first blocks.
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

// Splits output_from_llm logs ("== <ts> START" ... "== <ts> END") into newest-first blocks.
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
        $content = trim(implode("\n", array_map('strval', $block['content'] ?? [])), "\r\n");
        if ($content === '') {
            return;
        }
        $blocks[] = [
            'start_time' => strval($block['start_time'] ?? ''),
            'end_time' => strval($block['end_time'] ?? ''),
            'content' => $content,
            'npc_name' => extractLlmNpcName($content, 'llm_output'),
        ];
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

// Renders one collapsible LLM context/output block.
function renderLlmBlock(string $npcName, string $timeHtml, string $content, bool $timeOnly): void
{
    echo '<details class="log-entry llm-block llm-collapsible">';
    echo '<summary class="llm-summary">';
    echo '<div class="llm-summary-main' . ($timeOnly ? ' llm-summary-main-time-only' : '') . '">';
    if ($timeOnly) {
        echo '<div class="llm-summary-title llm-summary-title-time">' . $timeHtml . '</div>';
    } else {
        echo '<div class="llm-summary-title">' . h($npcName !== '' ? $npcName : 'Unknown NPC') . '</div>';
        echo '<div class="llm-summary-subtitle">' . $timeHtml . '</div>';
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
    echo '<div class="log-message"><pre class="llm-content">' . h($content) . '</pre></div>';
    echo '</div>';
    echo '</details>';
}

// Renders one log card (search, level filters, entries) plus its expand modal.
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

    $resolvedPath = '';
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            $resolvedPath = $candidate;
            break;
        }
    }
    $displayPath = $resolvedPath !== '' ? $resolvedPath : ($candidates[0] ?? '');
    $exists = $resolvedPath !== '';
    $readable = $exists && is_readable($resolvedPath);
    $fileSize = $exists ? intval(@filesize($resolvedPath)) : 0;
    $entries = [];
    $contextBlocks = [];
    $outputBlocks = [];

    if ($readable) {
        $rawLines = tailFile($resolvedPath, 6000);
        if ($isLlmContextMode) {
            $contextBlocks = parseLlmContextBlocks($rawLines);
        } elseif ($isLlmOutputMode) {
            $outputBlocks = parseLlmOutputBlocks($rawLines);
        } else {
            $entries = array_reverse(parseStructuredLogEntries($rawLines));
        }
    }

    echo '<section class="log-section">';
    echo '<div class="section-header">';
    echo '<h2>' . h($title) . '</h2>';
    echo '<button class="expand-button" type="button" data-source="' . h($id) . '_container" data-modal="' . h($id) . '_modal" title="Expand" aria-label="Expand ' . h($title) . '">';
    echo '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 14H5v5h5v-2H7v-3zm-2-4h2V7h3V5H5v5zm12 7h-3v2h5v-5h-2v3zM14 5v2h3v3h2V5h-5z"/></svg>';
    echo '</button>';
    echo '</div>';
    echo '<div class="source-meta">Source: <code>' . h($displayPath !== '' ? $displayPath : 'Path unresolved') . '</code></div>';
    echo '<div class="search-container">';
    echo '<input class="search-input" type="text" placeholder="Search in ' . h($title) . '..." data-target="' . h($id) . '_container" aria-label="Search in ' . h($title) . '">';
    echo '</div>';

    if ($isSpecialMode) {
        echo '<div class="llm-section-controls">';
        echo '<button class="filter-btn llm-section-btn" type="button" data-target="' . h($id) . '_container" data-details-action="open">Open all</button>';
        echo '<button class="filter-btn llm-section-btn" type="button" data-target="' . h($id) . '_container" data-details-action="close">Collapse all</button>';
        echo '</div>';
    } else {
        echo '<div class="log-filter-container" id="' . h($id) . '_filters">';
        echo '<div class="filter-header">Filter by Level:</div>';
        echo '<div class="filter-controls">';
        echo '<button class="filter-btn" type="button" data-action="all" data-container="' . h($id) . '">All</button>';
        echo '<button class="filter-btn" type="button" data-action="none" data-container="' . h($id) . '">None</button>';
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

    $itemCount = count($entries);
    if ($isLlmContextMode) {
        $itemCount = count($contextBlocks);
    } elseif ($isLlmOutputMode) {
        $itemCount = count($outputBlocks);
    }

    echo '<div class="log-container" id="' . h($id) . '_container" data-level-filter="' . ($isSpecialMode ? '0' : '1') . '">';
    if (!$exists) {
        echo '<div class="info-message">Log file does not exist yet.';
        if (count($candidates) > 0) {
            echo '<div class="checked-paths"><span>Checked paths:</span>';
            foreach ($candidates as $path) {
                echo '<code>' . h($path) . '</code>';
            }
            echo '</div>';
        }
        echo '</div>';
    } elseif (!$readable) {
        echo '<div class="error-message">Log file is not readable: <code>' . h($resolvedPath) . '</code></div>';
    } elseif ($itemCount === 0) {
        echo '<div class="info-message">Log is empty (' . h(strval($fileSize)) . ' bytes).</div>';
    } elseif ($isLlmContextMode) {
        foreach ($contextBlocks as $block) {
            $timestamp = trim(strval($block['timestamp'] ?? ''));
            renderLlmBlock(
                trim(strval($block['npc_name'] ?? '')),
                buildLlmSummaryTimeRangeHtml($timestamp),
                trim(strval($block['content'] ?? '')),
                $isLlmContextFastMode
            );
        }
    } elseif ($isLlmOutputMode) {
        foreach ($outputBlocks as $block) {
            renderLlmBlock(
                trim(strval($block['npc_name'] ?? '')),
                buildLlmSummaryTimeRangeHtml(trim(strval($block['start_time'] ?? '')), trim(strval($block['end_time'] ?? ''))),
                strval($block['content'] ?? ''),
                false
            );
        }
    } else {
        foreach ($entries as $entry) {
            $timestamp = trim(strval($entry['timestamp'] ?? ''));
            $level = trim(strval($entry['level'] ?? ''));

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
                    echo '<div class="timestamp" data-utc="' . h($iso) . '">' . h($timestamp) . ' UTC</div>';
                } else {
                    echo '<div class="timestamp">' . h($timestamp) . '</div>';
                }
            }
            if ($level !== '') {
                echo '<div class="log-level">' . h(strtoupper($level)) . '</div>';
            }
            echo '<div class="log-message">' . h(strval($entry['message'] ?? '')) . '</div>';
            echo '</div>';
        }
    }
    echo '</div>';
    echo '</section>';

    echo '<div id="' . h($id) . '_modal" class="log-modal" role="dialog" aria-modal="true" aria-label="' . h($title) . '">';
    echo '<div class="log-modal-content">';
    echo '<div class="log-modal-header">';
    echo '<h2 class="log-modal-title">' . h($title) . '</h2>';
    echo '<button class="close-modal" type="button" data-close-modal="' . h($id) . '_modal" aria-label="Close">&times;</button>';
    echo '</div>';
    echo '<div class="modal-search-container">';
    echo '<input type="text" class="modal-search-input" placeholder="Search in ' . h($title) . '..." data-target="' . h($id) . '_modal_content" aria-label="Search in ' . h($title) . '">';
    echo '</div>';
    echo '<div class="log-modal-body"><div id="' . h($id) . '_modal_content"></div></div>';
    echo '</div>';
    echo '</div>';
}

$logDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR;
$logSources = [
    [
        'id' => 'stobe_php_error',
        'title' => 'Apache Logs (apache_error.log)',
        'candidates' => [$logDir . 'apache_error.log', $logDir . 'php_error.log'],
    ],
    [
        'id' => 'stobe_server',
        'title' => 'Stobe Server (stobeserver.log)',
        'candidates' => [$logDir . 'stobeserver.log'],
    ],
    [
        'id' => 'stobe_llm_output',
        'title' => 'LLM Output (output_from_llm.log)',
        'special' => 'llm_output',
        'candidates' => [$logDir . 'output_from_llm.log'],
    ],
    [
        'id' => 'stobe_llm_context',
        'title' => 'LLM Context (context_sent_to_llm.log)',
        'special' => 'llm_context',
        'candidates' => [$logDir . 'context_sent_to_llm.log'],
    ],
    [
        'id' => 'stobe_llm_context_fast',
        'title' => 'LLM Context Fast (context_sent_to_llm_fast.log)',
        'special' => 'llm_context',
        'candidates' => [$logDir . 'context_sent_to_llm_fast.log'],
    ],
    [
        'id' => 'stobe_import',
        'title' => 'Stobe Import (stobe_import.log)',
        'candidates' => [$logDir . 'stobe_import.log'],
    ],
    [
        'id' => 'stobe_relationship_worker',
        'title' => 'Relationship Worker (relationship_worker.log)',
        'candidates' => [$logDir . 'relationship_worker.log'],
    ],
];

// Lazy panel: the page shell loads first, then fetches the log cards.
if (isset($_GET['log_panel'])) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    if (strtoupper(strval($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        http_response_code(405);
        echo '<div class="error-message" role="alert">Method not allowed.</div>';
        exit;
    }
    if ($_GET['log_panel'] !== 'stobe') {
        http_response_code(400);
        echo '<div class="error-message" role="alert">Unknown log panel.</div>';
        exit;
    }
    foreach ($logSources as $source) {
        renderLogSection($source);
    }
    exit;
}

$embedParam = strtolower(trim(strval($_GET['embed'] ?? '')));
$isEmbedded = in_array($embedParam, ['1', 'true', 'yes', 'on'], true);
$cssVersion = (int)@filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'css' . DIRECTORY_SEPARATOR . 'server-logs.css');
$themeVersion = (int)@filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'css' . DIRECTORY_SEPARATOR . 'stobe-theme.css');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>STOBE Server Logs</title>
    <link rel="icon" type="image/x-icon" href="images/favicon.ico">
    <?php if (!$isEmbedded): ?>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <?php endif; ?>
    <link rel="stylesheet" href="css/main.css">
    <?php if ($isEmbedded): ?>
    <link rel="stylesheet" href="css/stobe-theme.css?v=<?= $themeVersion ?>">
    <?php else: ?>
    <link rel="stylesheet" href="css/navbar.css">
    <?php endif; ?>
    <link rel="stylesheet" href="css/server-logs.css?v=<?= $cssVersion ?>">
</head>
<body class="server-logs-page">
<?php if (!$isEmbedded) include(__DIR__ . DIRECTORY_SEPARATOR . 'tmpl' . DIRECTORY_SEPARATOR . 'navbar.php'); ?>

<main class="server-logs-main<?= $isEmbedded ? ' is-embedded' : '' ?>">
    <section class="server-logs-shell" id="serverLogsPanel" data-loaded="0">
        <div class="title-container">
            <h1>STOBE Server Logs</h1>
            <div class="toolbar-actions">
                <a class="refresh-button diagnostics-button" href="http://127.0.0.1:7135/download-diagnostics" target="diagnosticsDownloadFrame" title="Generate the DwemerDistro Launcher diagnostic report and download it through your browser">
                    <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M4 0h5.086A1.5 1.5 0 0 1 10.146.44l3.414 3.414A1.5 1.5 0 0 1 14 4.914V14a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V2a2 2 0 0 1 2-2zm5 1.5V4a.5.5 0 0 0 .5.5h2.5L9 1.5zM5 7.5h6V9H5V7.5zm0 3h6V12H5v-1.5z"/></svg>
                    <span>Download Logs</span>
                </a>
                <button class="refresh-button" type="button" id="refreshLogsButton" title="Reload STOBE logs">
                    <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 3a5 5 0 0 0-5 5H1l3.5 3.5L8 8H6a2 2 0 1 1 2 2v2a4 4 0 1 0-4-4H2a6 6 0 1 1 6 6v-2a4 4 0 0 0 0-8z"/></svg>
                    <span>Refresh Logs</span>
                </button>
                <button class="refresh-button" type="button" id="timezoneButton" title="Toggle UTC/local browser time">
                    <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 3.5a.5.5 0 0 0-1 0V9a.5.5 0 0 0 .252.434l3.5 2a.5.5 0 0 0 .496-.868L8 8.71V3.5z"/><path d="M8 16A8 8 0 1 0 8 0a8 8 0 0 0 0 16zm7-8A7 7 0 1 1 1 8a7 7 0 0 1 14 0z"/></svg>
                    <span>Timezone: UTC</span>
                </button>
                <div class="toolbar-menu" data-toolbar-menu>
                    <button class="refresh-button toolbar-menu-toggle" type="button" id="toolbarMenuButton" aria-haspopup="menu" aria-expanded="false" aria-controls="toolbarMenu" title="More log options">
                        <span>Other Logs</span>
                        <svg class="toolbar-menu-caret" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M3.5 5.5h9L8 11z"/></svg>
                    </button>
                    <div class="toolbar-menu-panel" id="toolbarMenu" role="menu" aria-labelledby="toolbarMenuButton" hidden>
                        <button class="toolbar-menu-item" type="button" role="menuitem" id="downloadVisibleLogsButton">
                            <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 0a1 1 0 0 1 1 1v6h2.586l-2.293 2.293a1 1 0 0 1-1.414 0L5.586 7H8V1a1 1 0 0 1 1-1zM4 11h8a2 2 0 0 1 2 2v1a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-1a2 2 0 0 1 2-2z"/></svg>
                            <span>Download visible logs (.txt)</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <div class="file-log-grid" id="serverLogsGrid" aria-live="polite">
            <div class="info-message" role="status">Loading logs...</div>
        </div>
    </section>
</main>

<!-- Receives the launcher diagnostic report download so this page never navigates away. -->
<iframe name="diagnosticsDownloadFrame" title="Launcher diagnostics download target" tabindex="-1" aria-hidden="true" hidden></iframe>

<script>
(function() {
    const TIMEZONE_KEY = 'stobe_server_logs_timezone';
    const LOCAL_MODE = 'local';
    const UTC_MODE = 'utc';
    const logPanelUrl = <?= json_encode(strval($_SERVER['SCRIPT_NAME'] ?? 'logs.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>;
    const diagnosticsDownloadOrigin = 'http://127.0.0.1:7135';
    const diagnosticsDownloadFrame = document.querySelector('iframe[name="diagnosticsDownloadFrame"]');
    const panel = document.getElementById('serverLogsPanel');
    const grid = document.getElementById('serverLogsGrid');
    const timezoneButton = document.getElementById('timezoneButton');
    const menu = document.querySelector('[data-toolbar-menu]');

    function readStoredTimezone() {
        try {
            return localStorage.getItem(TIMEZONE_KEY) || UTC_MODE;
        } catch (error) {
            return UTC_MODE;
        }
    }

    let useLocalTime = readStoredTimezone() === LOCAL_MODE;
    let panelLoadPromise = null;
    let diagnosticsLoadingButton = null;
    let diagnosticsLoadingTimeout = null;

    function clearDiagnosticsLoading() {
        if (diagnosticsLoadingButton) {
            diagnosticsLoadingButton.removeAttribute('aria-busy');
            diagnosticsLoadingButton.removeAttribute('aria-disabled');
        }
        if (diagnosticsLoadingTimeout !== null) {
            window.clearTimeout(diagnosticsLoadingTimeout);
        }
        diagnosticsLoadingButton = null;
        diagnosticsLoadingTimeout = null;
    }

    document.querySelectorAll('.diagnostics-button').forEach((button) => {
        button.addEventListener('click', (event) => {
            if (button.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }
            clearDiagnosticsLoading();
            diagnosticsLoadingButton = button;
            button.setAttribute('aria-busy', 'true');
            button.setAttribute('aria-disabled', 'true');
            diagnosticsLoadingTimeout = window.setTimeout(clearDiagnosticsLoading, 120000);
        });
    });

    // The launcher posts a message back once the report download is ready or failed.
    window.addEventListener('message', (event) => {
        if (event.origin !== diagnosticsDownloadOrigin
            || !diagnosticsDownloadFrame
            || event.source !== diagnosticsDownloadFrame.contentWindow
            || !event.data
            || (event.data.type !== 'dwemerdistro-diagnostics-ready'
                && event.data.type !== 'dwemerdistro-diagnostics-error')) {
            return;
        }
        clearDiagnosticsLoading();
    });

    function formatUtc(date) {
        const pad = (value) => String(value).padStart(2, '0');
        return date.getUTCFullYear() + '-' +
            pad(date.getUTCMonth() + 1) + '-' +
            pad(date.getUTCDate()) + ' ' +
            pad(date.getUTCHours()) + ':' +
            pad(date.getUTCMinutes()) + ':' +
            pad(date.getUTCSeconds()) + ' UTC';
    }

    function convertTimestampElements(scope) {
        (scope || document).querySelectorAll('.timestamp[data-utc], .time-value[data-utc]').forEach((element) => {
            const date = new Date(element.getAttribute('data-utc') || '');
            if (Number.isNaN(date.getTime())) {
                return;
            }
            element.textContent = useLocalTime ? (date.toLocaleString() + ' Local') : formatUtc(date);
        });
    }

    function updateTimezoneButtonText() {
        const span = timezoneButton ? timezoneButton.querySelector('span') : null;
        if (span) {
            span.textContent = useLocalTime ? 'Timezone: Local' : 'Timezone: UTC';
        }
    }

    async function copyText(text) {
        const value = String(text || '');
        if (value === '') {
            return false;
        }
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(value);
                return true;
            }
        } catch (error) {
            // Fall back to a temporary textarea below.
        }
        try {
            const textarea = document.createElement('textarea');
            textarea.value = value;
            textarea.setAttribute('readonly', 'readonly');
            textarea.style.position = 'fixed';
            textarea.style.top = '-9999px';
            document.body.appendChild(textarea);
            textarea.select();
            const copied = document.execCommand('copy');
            document.body.removeChild(textarea);
            return copied;
        } catch (error) {
            return false;
        }
    }

    function applySearchToContainer(container, query) {
        const q = query.trim().toLowerCase();
        container.querySelectorAll('.log-entry').forEach((row) => {
            row.style.display = (!q || (row.textContent || '').toLowerCase().includes(q)) ? '' : 'none';
        });
    }

    function updateLevelCounts(containerId) {
        const container = document.getElementById(containerId + '_container');
        if (!container) {
            return;
        }
        ['error', 'warn', 'info', 'debug', 'trace'].forEach((level) => {
            const countEl = document.getElementById(containerId + '_' + level + '_count');
            if (countEl) {
                countEl.textContent = String(container.querySelectorAll('.log-entry[data-level="' + level + '"]').length);
            }
        });
    }

    function applyLevelFilters(containerId) {
        const container = document.getElementById(containerId + '_container');
        if (!container) {
            return;
        }
        const queryInput = document.querySelector('.search-input[data-target="' + containerId + '_container"]');
        const query = queryInput ? (queryInput.value || '').trim().toLowerCase() : '';
        const levelEnabled = {};
        document.querySelectorAll('.level-filter[data-container="' + containerId + '"]').forEach((checkbox) => {
            levelEnabled[checkbox.dataset.level] = checkbox.checked;
        });
        container.querySelectorAll('.log-entry').forEach((entry) => {
            const level = entry.dataset.level || '';
            const levelPass = !level || !!levelEnabled[level];
            const searchPass = !query || (entry.textContent || '').toLowerCase().includes(query);
            entry.style.display = levelPass && searchPass ? '' : 'none';
        });
    }

    function initializeLogControls(root) {
        root.querySelectorAll('.search-input').forEach((input) => {
            input.addEventListener('input', () => {
                applyLevelFilters((input.dataset.target || '').replace('_container', ''));
            });
        });

        root.querySelectorAll('.modal-search-input').forEach((input) => {
            input.addEventListener('input', () => {
                const target = document.getElementById(input.dataset.target || '');
                if (target) {
                    applySearchToContainer(target, input.value || '');
                }
            });
        });

        root.querySelectorAll('.level-filter').forEach((checkbox) => {
            checkbox.addEventListener('change', () => {
                applyLevelFilters(checkbox.dataset.container || '');
            });
        });

        root.querySelectorAll('.filter-btn[data-action]').forEach((button) => {
            button.addEventListener('click', () => {
                const containerId = button.dataset.container || '';
                document.querySelectorAll('.level-filter[data-container="' + containerId + '"]').forEach((checkbox) => {
                    checkbox.checked = button.dataset.action === 'all';
                });
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.llm-section-btn').forEach((button) => {
            button.addEventListener('click', () => {
                const container = document.getElementById(button.dataset.target || '');
                if (!container) {
                    return;
                }
                container.querySelectorAll('details.llm-collapsible').forEach((entry) => {
                    entry.open = button.dataset.detailsAction === 'open';
                });
            });
        });

        root.querySelectorAll('.log-container[data-level-filter="1"]').forEach((container) => {
            const containerId = (container.id || '').replace('_container', '');
            if (containerId !== '') {
                updateLevelCounts(containerId);
                applyLevelFilters(containerId);
            }
        });

        root.querySelectorAll('.expand-button').forEach((button) => {
            button.addEventListener('click', () => {
                const modalId = button.getAttribute('data-modal') || '';
                const source = document.getElementById(button.getAttribute('data-source') || '');
                const modal = document.getElementById(modalId);
                const modalContent = document.getElementById(modalId + '_content');
                if (!source || !modal || !modalContent) {
                    return;
                }
                modalContent.innerHTML = '<div class="log-container">' + source.innerHTML + '</div>';
                modal.style.display = 'block';
                convertTimestampElements(modal);
            });
        });

        convertTimestampElements(root);
    }

    // Fetches the log cards from ?log_panel=stobe; force=true re-reads the files.
    function loadLogPanel(force) {
        if (panelLoadPromise) {
            return panelLoadPromise;
        }
        if (panel.dataset.loaded === '1' && !force) {
            return Promise.resolve(true);
        }

        panelLoadPromise = (async () => {
            grid.setAttribute('aria-busy', 'true');
            grid.innerHTML = '<div class="info-message" role="status">Loading logs...</div>';
            try {
                const url = new URL(logPanelUrl, window.location.href);
                url.search = '';
                url.searchParams.set('log_panel', 'stobe');
                const response = await fetch(url.toString(), {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'Accept': 'text/html' },
                });
                if (!response.ok) {
                    throw new Error('HTTP ' + String(response.status));
                }
                grid.innerHTML = await response.text();
                panel.dataset.loaded = '1';
                initializeLogControls(grid);
                return true;
            } catch (error) {
                grid.innerHTML = '<div class="error-message" role="alert">Could not load logs. <button class="filter-btn lazy-panel-retry" type="button">Retry</button></div>';
                const retryButton = grid.querySelector('.lazy-panel-retry');
                if (retryButton) {
                    retryButton.addEventListener('click', () => loadLogPanel(true));
                }
                return false;
            } finally {
                grid.removeAttribute('aria-busy');
                panelLoadPromise = null;
            }
        })();

        return panelLoadPromise;
    }

    function downloadVisibleLogs() {
        const chunks = [];
        grid.querySelectorAll('.log-section').forEach((section) => {
            const titleNode = section.querySelector('.section-header h2');
            chunks.push('==== ' + (titleNode ? titleNode.textContent.trim() : 'Log') + ' ====');
            section.querySelectorAll('.log-entry').forEach((row) => {
                if (window.getComputedStyle(row).display === 'none') {
                    return;
                }
                const line = String(row.textContent || '').replace(/\r?\n$/, '');
                if (line !== '') {
                    chunks.push(line);
                }
            });
            chunks.push('');
        });

        const now = new Date();
        const stamp = [
            now.getUTCFullYear(),
            String(now.getUTCMonth() + 1).padStart(2, '0'),
            String(now.getUTCDate()).padStart(2, '0'),
            String(now.getUTCHours()).padStart(2, '0'),
            String(now.getUTCMinutes()).padStart(2, '0'),
            String(now.getUTCSeconds()).padStart(2, '0')
        ].join('');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([chunks.join('\n')], { type: 'text/plain;charset=utf-8' }));
        link.download = 'stobe_logs_' + stamp + '.txt';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(link.href);
    }

    function closeToolbarMenu(returnFocus) {
        if (!menu || !menu.classList.contains('open')) {
            return;
        }
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        menu.classList.remove('open');
        menu.querySelector('.toolbar-menu-panel').hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
        if (returnFocus) {
            toggle.focus();
        }
    }

    function openToolbarMenu() {
        const menuPanel = menu.querySelector('.toolbar-menu-panel');
        menu.classList.add('open');
        menuPanel.hidden = false;
        menu.querySelector('.toolbar-menu-toggle').setAttribute('aria-expanded', 'true');
        const firstItem = menuPanel.querySelector('.toolbar-menu-item');
        if (firstItem) {
            firstItem.focus();
        }
    }

    if (menu) {
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const menuPanel = menu.querySelector('.toolbar-menu-panel');
        toggle.addEventListener('click', () => {
            if (menu.classList.contains('open')) {
                closeToolbarMenu(false);
            } else {
                openToolbarMenu();
            }
        });
        toggle.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                openToolbarMenu();
            }
        });
        menuPanel.addEventListener('keydown', (event) => {
            if (event.key === 'Tab') {
                closeToolbarMenu(false);
            }
        });
        menuPanel.addEventListener('click', (event) => {
            if (event.target && event.target.closest('.toolbar-menu-item')) {
                closeToolbarMenu(true);
            }
        });
        document.addEventListener('click', (event) => {
            if (!menu.contains(event.target)) {
                closeToolbarMenu(false);
            }
        });
    }

    document.getElementById('downloadVisibleLogsButton').addEventListener('click', downloadVisibleLogs);
    document.getElementById('refreshLogsButton').addEventListener('click', () => loadLogPanel(true));

    if (timezoneButton) {
        timezoneButton.addEventListener('click', () => {
            useLocalTime = !useLocalTime;
            try {
                localStorage.setItem(TIMEZONE_KEY, useLocalTime ? LOCAL_MODE : UTC_MODE);
            } catch (error) {
                // The toggle still works for this page view.
            }
            updateTimezoneButtonText();
            convertTimestampElements(document);
        });
    }

    document.body.addEventListener('click', async (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const closeButton = target ? target.closest('.close-modal') : null;
        if (closeButton) {
            const modal = document.getElementById(closeButton.getAttribute('data-close-modal') || '');
            if (modal) {
                modal.style.display = 'none';
            }
            return;
        }

        if (target && target.classList.contains('log-modal')) {
            target.style.display = 'none';
            return;
        }

        const copyButton = target ? target.closest('.copy-llm-btn') : null;
        if (!copyButton) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        const contentNode = copyButton.closest('.llm-block')?.querySelector('.llm-content');
        const content = contentNode ? String(contentNode.textContent || '').replace(/\s+$/, '') : '';
        const copied = await copyText(content);
        copyButton.classList.remove('copied', 'failed');
        copyButton.classList.add(copied ? 'copied' : 'failed');
        copyButton.setAttribute('title', copied ? 'Copied' : 'Copy failed');
        window.setTimeout(() => {
            copyButton.classList.remove('copied', 'failed');
            copyButton.setAttribute('title', 'Copy to clipboard');
        }, 1200);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        document.querySelectorAll('.log-modal').forEach((modal) => {
            modal.style.display = 'none';
        });
        closeToolbarMenu(true);
    });

    updateTimezoneButtonText();
    loadLogPanel(false);
})();
</script>
<?php if (!$isEmbedded): ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php endif; ?>
</body>
</html>
