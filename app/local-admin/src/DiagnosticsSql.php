<?php
declare(strict_types=1);

const DIAGNOSTICS_SQL_MIN_MS = 50;
const DIAGNOSTICS_SQL_LIMIT = 3;
const DIAGNOSTICS_SQL_TEMPLATE_BYTES = 800;

function diagnostics_sql_template(string $query): ?string {
    if (strlen($query) > 32768) return null;

    // Tokenize the whole statement. Ambiguous escapes and unknown syntax fail closed.
    $tokens = <<<'PATTERN'
~\G(?:
    (?<space>\s+|/\*(?:(?!/\*|\*/).)*\*/|--(?=\s)[^\r\n]*|\#[^\r\n]*)
  | (?<value>'(?:[^'\\]|'')*'|"(?:[^"\\]|"")*"|(?<!\w)(?:0x[0-9a-f]+|0b[01]+|(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?)(?!\w)|:[a-z_][a-z_0-9]*)
  | (?<sql>`[a-z_][a-z_0-9]*`|[a-z_][a-z_0-9]*|/(?!\*)|[!%&()*+,.:<=>?^|\~-])
)~isx
PATTERN;
    $query = rtrim($query);
    if (str_ends_with($query, ';')) $query = substr($query, 0, -1);
    $offset = 0;
    $template = '';
    while ($offset < strlen($query)) {
        if (preg_match($tokens, $query, $token, PREG_UNMATCHED_AS_NULL, $offset) !== 1) return null;
        $template .= $token['space'] !== null ? ' ' : ($token['value'] !== null ? '?' : $token['sql']);
        $offset += strlen($token[0]);
    }

    $template = trim((string) preg_replace('/ +/', ' ', $template));
    if (!preg_match('/^(?:SELECT|WITH|INSERT|UPDATE|DELETE|REPLACE)\b/i', $template)) return null;
    return $template;
}

function diagnostics_sql_sample(string $stage, float $ms, string $query): ?array {
    $template = diagnostics_sql_template($query);
    if ($template === null) return null;

    $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5);
    $caller = ($frames[3]['function'] ?? null) === 'wquery' ? ($frames[3] ?? []) : ($frames[2] ?? []);
    $file = basename($caller['file'] ?? '');
    $line = $caller['line'] ?? 0;
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,80}\.php$/D', $file) || $line < 1) return null;

    return [
        'id'=>substr(hash('sha256', $template), 0, 16),
        'stage'=>$stage,
        'ms'=>$ms,
        'file'=>$file,
        'line'=>$line,
        'template'=>substr($template, 0, DIAGNOSTICS_SQL_TEMPLATE_BYTES),
        'truncated'=>strlen($template) > DIAGNOSTICS_SQL_TEMPLATE_BYTES,
    ];
}
