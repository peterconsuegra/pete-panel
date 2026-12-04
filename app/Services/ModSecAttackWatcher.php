<?php

namespace App\Services;

/**
 * Reads the requests ModSecurity (OWASP CRS) blocked from its JSON audit log
 * (/var/log/apache2/modsec_audit.log, shared with the php container) and groups
 * them by client IP, so a sustained attack can be reported.
 */
class ModSecAttackWatcher
{
    public const LOG_FILE = '/var/log/apache2/modsec_audit.log';

    /** Never read more than this per run: a flood would otherwise stall the scheduler. */
    private const MAX_BYTES_PER_RUN = 64 * 1024 * 1024;

    /** CRS rule file prefix => attack type. */
    public const CATEGORIES = [
        '911' => 'Disallowed HTTP method',
        '913' => 'Security scanner',
        '920' => 'Malformed request',
        '921' => 'HTTP request smuggling',
        '922' => 'Multipart attack',
        '930' => 'Path traversal / local file access',
        '931' => 'Remote file inclusion',
        '932' => 'Remote command execution',
        '933' => 'PHP code injection',
        '934' => 'Code injection',
        '941' => 'Cross-site scripting (XSS)',
        '942' => 'SQL injection',
        '943' => 'Session fixation',
        '944' => 'Java attack',
    ];

    /**
     * Blocked requests written to the log since $state's offset.
     *
     * @param array{inode?:int,offset?:int} $state
     * @return array{0:list<array{ip:string,host:string,request:string,time:string,categories:list<string>}>,1:array{inode:int,offset:int}}
     */
    public static function readNew(string $file, array $state, bool $fromStart = false): array
    {
        clearstatcache(true, $file);
        if (! is_readable($file)) {
            return [[], ['inode' => 0, 'offset' => 0]];
        }

        $inode = (int) @fileinode($file);
        $size  = (int) @filesize($file);

        if (! $fromStart && ! isset($state['offset'])) {
            // First run: start at the end, so old history does not trigger alerts.
            return [[], ['inode' => $inode, 'offset' => $size]];
        }

        $offset = (int) ($state['offset'] ?? 0);
        if ($fromStart || ($state['inode'] ?? 0) !== $inode || $offset > $size) {
            $offset = 0; // rotated or truncated: the current file is all new
        }
        if ($size - $offset > self::MAX_BYTES_PER_RUN) {
            $offset = $size - self::MAX_BYTES_PER_RUN;
        }

        $blocked = [];
        $handle  = @fopen($file, 'rb');
        if (! $handle) {
            return [[], ['inode' => $inode, 'offset' => $offset]];
        }
        fseek($handle, $offset);
        if ($offset > 0 && ! self::atLineStart($handle, $offset)) {
            fgets($handle); // finish the partial line
        }

        while (($line = fgets($handle)) !== false) {
            if (! str_ends_with($line, "\n")) {
                break; // being written: read it next run
            }
            $offset = ftell($handle);
            if (! str_contains($line, 'Access denied')) {
                continue;
            }
            $entry = self::parseEntry(json_decode($line, true));
            if ($entry !== null) {
                $blocked[] = $entry;
            }
        }
        fclose($handle);

        return [$blocked, ['inode' => $inode, 'offset' => $offset]];
    }

    /**
     * One audit log entry → the blocked request, or null when ModSecurity let it through.
     *
     * @return array{ip:string,host:string,request:string,time:string,categories:list<string>}|null
     */
    public static function parseEntry(mixed $entry): ?array
    {
        if (! is_array($entry)) {
            return null;
        }

        $messages = (array) ($entry['audit_data']['messages'] ?? []);
        $denied   = false;
        $cats     = [];
        foreach ($messages as $message) {
            $message = (string) $message;
            if (str_starts_with($message, 'Access denied')) {
                $denied = true;
            }
            if (preg_match('/\[id "(\d{3})\d{3}"\]/', $message, $m) && isset(self::CATEGORIES[$m[1]])) {
                $cats[self::CATEGORIES[$m[1]]] = true;
            }
        }
        if (! $denied) {
            return null;
        }

        $headers = array_change_key_case((array) ($entry['request']['headers'] ?? []), CASE_LOWER);

        return [
            'ip'         => (string) ($entry['transaction']['remote_address'] ?? 'unknown'),
            'host'       => strtolower((string) ($headers['host'] ?? '')),
            'request'    => mb_substr((string) ($entry['request']['request_line'] ?? ''), 0, 200),
            'time'       => (string) ($entry['transaction']['time'] ?? ''),
            'categories' => array_keys($cats),
        ];
    }

    /**
     * IPs blocked at least $threshold times, most active first.
     *
     * @param list<array{ip:string,host:string,request:string,time:string,categories:list<string>}> $blocked
     * @return list<array{ip:string,count:int,categories:array<string,int>,hosts:array<string,int>,examples:list<string>}>
     */
    public static function offenders(array $blocked, int $threshold): array
    {
        $byIp = [];
        foreach ($blocked as $request) {
            $ip = $request['ip'];
            $byIp[$ip] ??= ['ip' => $ip, 'count' => 0, 'categories' => [], 'hosts' => [], 'examples' => []];
            $byIp[$ip]['count']++;
            foreach ($request['categories'] as $category) {
                $byIp[$ip]['categories'][$category] = ($byIp[$ip]['categories'][$category] ?? 0) + 1;
            }
            if ($request['host'] !== '') {
                $byIp[$ip]['hosts'][$request['host']] = ($byIp[$ip]['hosts'][$request['host']] ?? 0) + 1;
            }
            if (count($byIp[$ip]['examples']) < 5 && ! in_array($request['request'], $byIp[$ip]['examples'], true)) {
                $byIp[$ip]['examples'][] = $request['request'];
            }
        }

        $offenders = array_values(array_filter($byIp, fn ($row) => $row['count'] >= $threshold));
        usort($offenders, fn ($a, $b) => $b['count'] <=> $a['count']);
        foreach ($offenders as &$row) {
            arsort($row['categories']);
            arsort($row['hosts']);
        }

        return $offenders;
    }

    private static function atLineStart($handle, int $offset): bool
    {
        fseek($handle, $offset - 1);
        $previous = fgetc($handle);
        fseek($handle, $offset);

        return $previous === "\n";
    }
}
