<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

/**
 * "Any graduate" on a position (Benjamin, 30 Dec 2026). The words used to be looked for in the CV as they are, so an
 * MBA with a law degree scored 0 for qualification. "Any graduate", "Graduate", "Any degree" and the like are now met
 * by any degree the CV shows: a bachelor's, or a master's (which needs one). Pure: tested directly.
 */
final class Graduate
{
    /** Is this requirement "any degree at all" ("Any graduate", "Graduate in any discipline", "Bachelor's degree")? */
    public static function asks(string $requirement): bool
    {
        $r = trim(preg_replace('/[\s.]+/u', ' ', mb_strtolower(str_replace('’', "'", $requirement))));
        $r = trim(preg_replace("/^(?:any|a|an|must be|should be|minimum|min)\s+(?:a\s+|an\s+)?|\s+(?:from|with|in|of)\s+(?:a |an )?(?:any|recogni[sz]ed)\b.*$|\s*\(?(?:any (?:discipline|stream|field|subject|specialisation|specialization))\)?$/u", '', $r));
        $r = trim(preg_replace('/^any\s+/', '', $r));
        return (bool) preg_match("/^(?:graduates?|graduation|degree|degree holder|graduate degree|college degree|university degree|bachelor'?s?|bachelor'?s? degree|ug degree|under ?graduate degree)$/u", $r);
    }

    /**
     * The degrees shown, in order: [['term' => 'MBA', 'offset' => 12], ...]. $loose for the qualifications field, where
     * "BE" is a degree; in a whole CV "be" is a word, so only the unmistakable forms count.
     */
    public static function degrees(string $text, bool $loose): array
    {
        $names = [
            "(?i:bachelor(?:'|’)?s?\\s+(?:of|in|degree)|\\bbachelors?\\b(?=\\s*[,;:(\\n]|\\s*$)|(?<!scrum )master(?:'|’)?s?\\s+(?:of|degree)|(?<!scrum )masters\\s+in|post[ -]?graduat(?:e|ion)\\b|\\bgraduated\\b|\\bgraduation\\b|\\bph\\.?\\s?d\\b)",
            '\b(?:B\.\s?E\b|B\.?\s?Tech|B\.\s?A\b|BA\b|B\.?\s?Sc\b|B\.?\s?Com\b|BBA|BBM|BCA|BMS|BSW|BHM|BFA|BAF|BPO?T|B\.?\s?Ed\b|B\.?\s?Arch|B\.?\s?Pharm|B\.\s?B\.\s?A|B\.\s?C\.\s?A|LL\.?\s?B|B\.\s?L\b|MBBS|BDS)',
            '\b(?:M\.\s?E\b|M\.?\s?Tech|M\.\s?A\b|M\.?\s?Sc\b|M\.?\s?Com\b|MBA|M\.\s?B\.\s?A|MCA|M\.\s?C\.\s?A|MSW|MHRM|PGDM|PGDBM|LL\.?\s?M)\b',
        ];
        $re = $loose ? '~' . implode('|', $names) . '|\b(?:be|ba|bl|me|ma|ms|bs|graduate)\b~iu' : '~' . implode('|', $names) . '~u';
        if (!preg_match_all($re, $text, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        return array_map(fn ($h) => ['term' => $h[0], 'offset' => $h[1]], $m[0]);
    }
}
