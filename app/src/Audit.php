<?php
declare(strict_types=1);

namespace Eshcol\Ats;

/** Who did what, and when. Written for every sign-in, change and file access. */
final class Audit
{
    /**
     * A one-way code for an email or mobile in the audit trail (10 Dec 2026, plan 4.2): the same address always gives
     * the same code, so a change can be proved, but the address cannot be read back. Null for an empty value.
     */
    public static function code(?string $value): ?string
    {
        $v = mb_strtolower(trim((string) $value));
        if ($v === '') {
            return null;
        }
        $v = str_contains($v, '@') ? $v : preg_replace('/\D+/', '', $v);
        return substr(\Eshcol\Ats\Secrets::mac(App::get(), $v, 'audit-contact'), 0, 16);
    }

    public static function log(string $action, ?string $entityType = null, ?int $entityId = null, ?array $detail = null): void
    {
        try {
            App::get()->db->insert('audit_log', [
                'user_id' => $_SESSION['uid'] ?? null,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'detail' => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null,
                'ip' => PHP_SAPI === 'cli' ? 'cli' : Http::ip(),
            ]);
        } catch (\Throwable $e) {
            // Auditing must never break the action being audited; the failure goes in the error log (plan 5.5).
            App::logError("audit trail: $action", $e);
        }
    }
}
