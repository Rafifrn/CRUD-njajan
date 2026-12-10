<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * Log context for a caught exception that never includes its message.
 * A QueryException message embeds the SQL with its bindings (customer name, phone, ...), so logging
 * the exception object writes PII to storage/logs (CWE-532, OWASP Logging Cheat Sheet "data to exclude").
 * We keep what is needed to debug: class, code/SQLSTATE, where it was thrown, plus the caller's ids.
 */
class SafeLog
{
    /** @param  array<string, int|string|null>  $ids  record ids only (user/tenant/order), never free text */
    public static function context(Throwable $e, array $ids = []): array
    {
        $context = [
            'exception' => $e::class,
            'code' => $e->getCode(),
            'at' => basename($e->getFile()).':'.$e->getLine(),
        ];

        if ($e instanceof QueryException) {
            $context['sqlstate'] = $e->errorInfo[0]
                ?? (preg_match('/SQLSTATE\[(\w+)\]/', $e->getMessage(), $m) ? $m[1] : null);
            $context['driver_code'] = $e->errorInfo[1] ?? null;
        }

        if ($previous = $e->getPrevious()) {
            $context['previous'] = $previous::class;
        }

        return $ids + $context;
    }
}
