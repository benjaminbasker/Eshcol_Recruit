<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\Db;

/**
 * The dictionary: finds skills, qualifications, places and job titles in text,
 * treating every synonym ("TallyPrime", "Tally ERP 9") as its one canonical name.
 * A word can belong to more than one category ("recruiter" is a skill and a job title),
 * so everything is looked up within its category.
 */
final class Skills
{
    public const CATEGORIES = ['skill', 'qualification', 'location', 'designation', 'locality'];

    /** @var array<string, array<string, string>> category => lowercase term => canonical */
    private array $terms = [];
    /** @var array<string, array<string, string[]>> category => lowercase canonical => its terms */
    private array $synonyms = [];
    /** @var array<string, list<string>> category => compiled regexes (in chunks: PCRE limits a pattern to about 30 KB) */
    private array $patterns = [];
    /** @var array<string, string> locality canonical => "City|Zone" */
    private array $localityArea = [];

    /** @var array{0:string, 1:array, 2:array, 3:array}|null the loaded dictionary, kept for the rest of the request */
    private static ?array $loaded = null;

    private ?Db $db = null;

    public function __construct(Db $db)
    {
        $this->db = $db;
        // With O*NET's titles the dictionary has about 13,000 entries: loaded once per request, and
        // again only if it changed (a cheap count and newest id tell).
        $stamp = implode(':', $db->one('SELECT COUNT(*) AS n, COALESCE(MAX(id), 0) AS m FROM skills_dictionary') ?: []);
        $this->stamp = $stamp;
        if (self::$loaded !== null && self::$loaded[0] === $stamp) {
            [, $this->terms, $this->synonyms, $this->localityArea] = self::$loaded;
            return;
        }
        self::$compiled = [];
        foreach ($db->all('SELECT term, canonical, category, area FROM skills_dictionary') as $r) {
            $t = mb_strtolower($r['term']);
            $this->terms[$r['category']][$t] = $r['canonical'];
            $this->synonyms[$r['category']][mb_strtolower($r['canonical'])][] = $t;
            if ($r['category'] === 'locality' && $r['area']) {
                $this->localityArea[$r['canonical']] = $r['area'];
            }
        }
        self::$loaded = [$stamp, $this->terms, $this->synonyms, $this->localityArea];
    }

    /** @var array<string, list<string>>|null requirement wording (key) => the matching words Claude wrote for it (5 Dec 2026) */
    private static ?array $reqTerms = null;
    /** @var array<string, list<array{a: list<string>, b: list<string>}>> requirement wording (key) => words that count when near each other (30 Dec 2026) */
    private static array $reqRules = [];
    /** @var array<string, array{0: list<string>, 1: list<string>}> requirement wording => [its terms, its patterns], for the words loaded now */
    private static array $reqCompiled = [];
    private static string $reqStamp = '';

    /** The matching words for each requirement (table requirement_terms), loaded once per request and again if they change. */
    private function requirementTerms(): array
    {
        if ($this->db === null) {
            return self::$reqTerms ?? [];
        }
        try {
            $stamp = implode(':', $this->db->one('SELECT COUNT(*) AS n, COALESCE(MAX(COALESCE(updated_at, created_at)), 0) AS m FROM requirement_terms') ?: []);
        } catch (\Throwable $e) {
            \Eshcol\Ats\App::logError('requirement words', $e);
            return [];
        }
        if (self::$reqTerms === null || self::$reqStamp !== $stamp) {
            self::$reqTerms = [];
            self::$reqRules = [];
            self::$reqCompiled = [];
            try {
                $rows = $this->db->all('SELECT phrase_key, terms, rules FROM requirement_terms');
            } catch (\Throwable) {
                $rows = $this->db->all('SELECT phrase_key, terms FROM requirement_terms'); // update 129 not applied yet
            }
            foreach ($rows as $r) {
                if ($rules = json_decode((string) ($r['rules'] ?? ''), true)) {
                    self::$reqRules[$r['phrase_key']] = (array) $rules;
                }
                self::$reqTerms[$r['phrase_key']] = array_values(array_filter(array_map(fn ($t) => mb_strtolower(trim((string) $t)), (array) json_decode((string) $r['terms'], true))));
            }
            self::$reqStamp = $stamp;
        }
        return self::$reqTerms;
    }

    /** Forgets the loaded words, so a change saved in this request is used at once (the stamp counts whole seconds). */
    public static function forgetRequirementTerms(): void
    {
        self::$reqTerms = null;
        self::$reqCompiled = [];
    }

    /** How a requirement's wording is kept: lower case, single spaces, at most 190 characters. */
    public static function phraseKey(string $phrase): string
    {
        return mb_substr(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $phrase))), 0, 190);
    }

    /** The matching words Claude wrote for this requirement, or []. */
    public function wordsFor(string $phrase): array
    {
        return $this->requirementTerms()[self::phraseKey($phrase)] ?? [];
    }

    /** The near rules kept for this requirement: words that count when they stand close together. */
    public function rulesFor(string $phrase): array
    {
        $this->requirementTerms();
        return self::$reqRules[self::phraseKey($phrase)] ?? [];
    }

    private string $stamp = '';
    /** @var array<string, list<string>> category => compiled patterns, shared for the request */
    private static array $compiled = [];

    /** Is this word or phrase in the dictionary, in any category (or the one given)? */
    public function knows(string $value, ?string $category = null): bool
    {
        $v = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
        foreach ($category ? [$category] : self::CATEGORIES as $cat) {
            if (isset($this->terms[$cat][$v]) || isset($this->synonyms[$cat][$v])) {
                return true;
            }
        }
        return false;
    }

    /** A locality's city (as the location dictionary names it) and, in Pune, its zone. */
    public function localityOf(string $locality): ?array
    {
        $canon = $this->canonical($locality, 'locality');
        $area = $this->localityArea[$canon] ?? null;
        if ($area === null) {
            return null;
        }
        [$city, $zone] = array_pad(explode('|', $area, 2), 2, '');
        return ['locality' => $canon, 'city' => $this->canonical($city, 'location'), 'town' => $city, 'zone' => $zone !== '' ? $zone : null];
    }

    /** Canonical name for a free-text value ("tallyprime" -> "Tally"); unknown values pass through. */
    public function canonical(string $value, ?string $category = null): string
    {
        $v = mb_strtolower(trim($value));
        foreach ($category ? [$category] : self::CATEGORIES as $cat) {
            if (isset($this->terms[$cat][$v])) {
                return $this->terms[$cat][$v];
            }
        }
        return trim($value);
    }

    /** Every term that counts as this value, in whichever categories know it, plus the value itself. */
    public function termsFor(string $value): array
    {
        $v = mb_strtolower(trim($value));
        $list = [$v];
        foreach (self::CATEGORIES as $cat) {
            $canon = isset($this->terms[$cat][$v]) ? mb_strtolower($this->terms[$cat][$v]) : (isset($this->synonyms[$cat][$v]) ? $v : null);
            if ($canon !== null) {
                $list[] = $canon;
                array_push($list, ...($this->synonyms[$cat][$canon] ?? []));
            }
        }
        // The words Claude wrote for this requirement (5 Dec 2026), each with its own dictionary synonyms.
        foreach ($this->wordsFor($value) as $w) {
            $list[] = $w;
            foreach (self::CATEGORIES as $cat) {
                $canon = isset($this->terms[$cat][$w]) ? mb_strtolower($this->terms[$cat][$w]) : null;
                if ($canon !== null && $cat === 'skill') {
                    $list[] = $canon;
                    array_push($list, ...($this->synonyms[$cat][$canon] ?? []));
                }
            }
        }
        return array_values(array_unique(array_filter($list)));
    }

    /**
     * Finds dictionary entries of one category in text.
     * @return array<string, array{term:string, offset:int}> canonical => first occurrence
     */
    public function find(string $text, string $category = 'skill'): array
    {
        $found = [];
        foreach ($this->matches($text, $category) as [$match, $offset]) {
            $canon = $this->terms[$category][mb_strtolower(preg_replace('/\s+/u', ' ', $match))] ?? null;
            if ($canon && !isset($found[$canon])) {
                $found[$canon] = ['term' => $match, 'offset' => $offset];
            }
        }
        return $found;
    }

    /**
     * Every match of one category's terms, in text order, longest first where two start together and
     * none overlapping ("sap fico" beats "sap"): the same result as one big pattern, from the chunks.
     * @return list<array{0:string, 1:int}>
     */
    private function matches(string $text, string $category): array
    {
        $this->patterns[$category] ??= (self::$compiled[$category] ??= $this->compileAll(array_keys($this->terms[$category] ?? [])));
        $all = [];
        foreach ($this->patterns[$category] as $re) {
            if (preg_match_all($re, $text, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[1] as [$match, $offset]) {
                    $all[] = [$match, $offset];
                }
            }
        }
        usort($all, fn ($a, $b) => [$a[1], -strlen($a[0])] <=> [$b[1], -strlen($b[0])]);
        $out = [];
        $end = -1;
        foreach ($all as $x) {
            if ($x[1] >= $end) {
                $out[] = $x;
                $end = $x[1] + strlen($x[0]);
            }
        }
        return $out;
    }

    /** Every occurrence of one category's entries, in text order: [canonical, offset]. */
    public function findAll(string $text, string $category): array
    {
        $out = [];
        foreach ($this->matches($text, $category) as [$match, $offset]) {
            $canon = $this->terms[$category][mb_strtolower(preg_replace('/\s+/u', ' ', $match))] ?? null;
            if ($canon) {
                $out[] = [$canon, $offset];
            }
        }
        return $out;
    }

    /**
     * Where any of a value's terms appear in text, or null. When none is there as written, a misspelt one is looked
     * for ("reconcilation" for "reconciliation"; see fuzzyLocate), and the hit is marked 'fuzzy'.
     */
    public function locate(string $text, string $value): ?array
    {
        $best = null;
        $this->requirementTerms(); // forgets the patterns below when the words changed
        $key = $this->stamp . '|' . $value;
        if (!isset(self::$reqCompiled[$key])) {
            if (count(self::$reqCompiled) > 300) {
                self::$reqCompiled = [];
            }
            $t = $this->termsFor($value);
            self::$reqCompiled[$key] = [$t, $this->compileAll($t, true)];
        }
        [$terms, $patterns] = self::$reqCompiled[$key];
        foreach ($patterns as $re) {
            if (preg_match($re, $text, $m, PREG_OFFSET_CAPTURE) && ($best === null || $m[1][1] < $best['offset'])) {
                $best = ['term' => $m[1][0], 'offset' => $m[1][1]];
            }
        }
        // Then words near each other ("led" near "sales engineers"), then a misspelling.
        return $best ?? WordMatch::near($text, $this->rulesFor($value)) ?? self::fuzzyLocate($text, $terms);
    }

    /** @var array<string, array{0: list<array{0:string,1:int,2:int}>, 1: array<string, list<int>>}> text hash => its words and an index by first letter */
    private static array $wordCache = [];

    /**
     * Misspellings (5 Dec 2026): finds a term in text when one word of it is off by a letter or two, the way CVs are
     * typed ("reconcilation", "reconsiliation", "taxtion", "recievable"). To stay safe:
     *  - only words of 6 letters or more may be misspelt ("statutary complaince" is found); short words must be exact;
     *  - one letter wrong in a word of 6 to 9 letters, two in a word of 10 or more;
     *  - the first letter must be right, and a term with a number in it ("GSTR-3B", "Tally ERP 9") must be exact.
     * Words are compared as whole words, in order, so "bank reconcilation" finds "Bank Reconcilation" but not "bank" alone.
     * @param list<string> $terms
     * @return array{term:string, offset:int, fuzzy:true}|null the earliest hit
     */
    public static function fuzzyLocate(string $text, array $terms): ?array
    {
        if ($text === '' || !$terms) {
            return null;
        }
        $key = md5($text);
        if (!isset(self::$wordCache[$key])) {
            if (count(self::$wordCache) > 40) {
                self::$wordCache = [];
            }
            $words = [];
            $index = [];
            preg_match_all('/\p{L}+/u', $text, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as $i => [$w, $off]) {
                $lw = mb_strtolower($w);
                $words[] = [$lw, $off, strlen($w)];
                $index[mb_substr($lw, 0, 1)][] = $i;
            }
            self::$wordCache[$key] = [$words, $index];
        }
        [$words, $index] = self::$wordCache[$key];
        $best = null;
        foreach ($terms as $term) {
            $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $term), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $parts = array_values(array_filter($parts, fn ($p) => $p !== 'and'));
            if (!$parts || count($parts) > 5 || preg_match('/\p{N}/u', implode('', $parts))
                || !array_filter($parts, fn ($p) => mb_strlen($p) >= 6)) {
                continue; // nothing long enough to be misspelt, or a number that must be exact
            }
            foreach ($index[mb_substr($parts[0], 0, 1)] ?? [] as $start) {
                if ($best !== null && $words[$start][1] >= $best['offset']) {
                    break;
                }
                if ($words[$start][0] === 'and') {
                    continue;
                }
                $fuzzy = 0;
                $i = $start;
                $okAll = true;
                foreach ($parts as $p) {
                    while (isset($words[$i]) && $words[$i][0] === 'and') {
                        $i++; // "&" is not a word; "and" in the CV is skipped like it is in the term
                    }
                    if (!isset($words[$i])) {
                        $okAll = false;
                        break;
                    }
                    $w = $words[$i][0];
                    if ($w !== $p) {
                        if (!self::nearWord($p, $w)) {
                            $okAll = false;
                            break;
                        }
                        $fuzzy++;
                    }
                    $i++;
                }
                if ($okAll && $fuzzy > 0) {
                    $end = $words[$i - 1][1] + $words[$i - 1][2];
                    $best = ['term' => substr($text, $words[$start][1], $end - $words[$start][1]), 'offset' => $words[$start][1], 'fuzzy' => true];
                    break;
                }
            }
        }
        return $best;
    }

    /** Is $w the word $p with a letter or two wrong (see fuzzyLocate)? */
    public static function nearWord(string $p, string $w): bool
    {
        $len = mb_strlen($p);
        if ($len < 6 || mb_substr($p, 0, 1) !== mb_substr($w, 0, 1)) {
            return false;
        }
        $max = $len >= 10 ? 2 : 1;
        if (abs(mb_strlen($w) - $len) > $max || strlen($p) > 255 || strlen($w) > 255) {
            return false;
        }
        return levenshtein($p, $w) <= $max;
    }

    /** The terms as whole-word patterns of at most about 20 KB each, longest terms first. */
    private function compileAll(array $terms, bool $loose = false): array
    {
        usort($terms, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $out = [];
        $chunk = [];
        $size = 0;
        foreach ($terms as $t) {
            $len = $loose ? strlen(WordMatch::pattern($t)) + 2 : strlen($t) + 8;
            if ($chunk && $size + $len > 20000) {
                $out[] = $this->compile($chunk, $loose);
                $chunk = [];
                $size = 0;
            }
            $chunk[] = $t;
            $size += $len;
        }
        if ($chunk) {
            $out[] = $this->compile($chunk, $loose);
        }
        return $out;
    }

    /** Whole-word, case-insensitive match; longest terms first so "sap fico" beats "sap". */
    private function compile(array $terms, bool $loose = false): string
    {
        if (!$terms) {
            return '';
        }
        usort($terms, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $alts = implode('|', array_map(fn ($t) => $loose ? WordMatch::pattern($t) : preg_replace('/\\\\ /', '\s+', preg_quote($t, '/')), $terms));
        return '/(?<![\p{L}\p{N}])(' . $alts . ')(?![\p{L}\p{N}])/iu';
    }

    /**
     * A forgiving pattern for one term, used when looking for a requirement in a CV (5 Dec 2026): spaces, hyphens,
     * dots and slashes between words may be there or not ("GSTR-3B", "GSTR 3B", "GSTR3B"), "and" and "&" are the
     * same, and the last word may end in s or es ("return" finds "returns"). Still whole words at both ends.
     */
    public static function loosePattern(string $term): string
    {
        $words = preg_split('/[\s\-_\/.]+/u', mb_strtolower(trim($term)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$words) {
            return preg_quote($term, '/');
        }
        $parts = [];
        $last = count($words) - 1;
        foreach ($words as $i => $w) {
            if ($w === 'and' || $w === '&') {
                $parts[] = '(?:and|&)';
                continue;
            }
            $p = preg_quote($w, '/');
            if ($i === $last && mb_strlen($w) > 3 && preg_match('/\p{L}$/u', $w) && !preg_match('/s$/u', $w)) {
                $p .= '(?:s|es)?';
            }
            $parts[] = $p;
        }
        return implode('[\s\-_\/.]*', $parts);
    }

    /** A readable snippet of text around an offset, with the matched term marked. */
    public static function snippet(string $text, int $offset, int $length, int $radius = 70): string
    {
        $start = max(0, $offset - $radius);
        $before = substr($text, $start, $offset - $start);
        $hit = substr($text, $offset, $length);
        $after = substr($text, $offset + $length, $radius);
        $clean = fn (string $s) => preg_replace('/\s+/u', ' ', mb_scrub($s));
        $lead = $start > 0 ? '…' : '';
        $tail = $offset + $length + $radius < strlen($text) ? '…' : '';
        return $lead . e($clean($before)) . '<mark>' . e($clean($hit)) . '</mark>' . e($clean($after)) . $tail;
    }
}
