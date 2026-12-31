<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

/**
 * How a requirement's words are found in a CV (Benjamin, 30 Dec 2026: "if the CV has only Hiring or hired or selected,
 * does our system recognise it as Recruitment?"). Pure: plain code, no database, no Claude.
 *
 * 1. Word forms: "sales hiring" also finds "sales recruitment"; "key account management" finds "Key Account Manager";
 *    "labour law" finds "labor law". Only words listed in FORMS change form. There is no general rule that cuts word
 *    endings, because "accounting" is not "account" and "engineering" is not "engineer".
 * 2. The other way round: "sales hiring" also finds "hired 40 sales staff" and "payroll processing" finds "processed
 *    monthly payroll": the action, up to three words, then the thing.
 * 3. Words near each other: a rule has two lists ("led, managed, headed" and "sales engineers, area sales managers").
 *    One of each within ten words of the same sentence counts, in either order.
 *
 * "Was hired by", "recruited as a trainee" are about the candidate, not work they did: never found as recruitment.
 */
final class WordMatch
{
    /** Most words allowed between the two halves of a near rule. */
    public const NEAR = 10;

    /** Someone else hired the candidate: these before or after "hired" or "recruited" mean it is not their own work. */
    private const HIRED = '(?<!was )(?<!got )(?<!been )(?<!were )(?<!being )(?<!am )(?:hired|recruited)(?!\s+(?:as|by|through|via|from|into|under|directly)\b)';
    private const HIRE = '(?:' . self::HIRED . '|hires?|hirings?|recruitments?|recruiting|recruiters?|recruits?)';

    /** Trigger words => every form that counts as the same action. A trigger not listed here is matched as written. */
    private const FORMS = [
        [['hiring', 'hire', 'hires', 'hired', 'recruitment', 'recruiting', 'recruit', 'recruited', 'recruiter'], self::HIRE],
        [['management', 'managing', 'managed', 'manage', 'manager'], '(?:manage(?:ment|d|s|rs?)?|managing)'],
        [['leadership', 'leading', 'led', 'leader'], '(?:led|leading|leaders?|leadership)'],
        [['heading', 'headed'], '(?:headed|heading|heads?)'],
        [['handling', 'handled', 'handle'], '(?:handl(?:e|es|ed|ing))'],
        [['supervision', 'supervising', 'supervised', 'supervise', 'supervisor'], '(?:supervis(?:e|es|ed|ing|ion|ors?))'],
        [['overseeing', 'oversaw', 'oversee'], '(?:overs(?:ee|ees|eeing|een|aw))'],
        [['coordination', 'coordinating', 'coordinated', 'coordinate', 'coordinator'], '(?:co[\s\-]?ordinat(?:e|es|ed|ing|ion|ors?))'],
        [['negotiation', 'negotiating', 'negotiated', 'negotiate'], '(?:negotiat(?:e|es|ed|ing|ions?|ors?))'],
        [['selling', 'sold', 'sell'], '(?:sell|sells|selling|sold)'],
        [['preparation', 'preparing', 'prepared', 'prepare'], '(?:prepar(?:e|es|ed|ing|ation))'],
        [['filing', 'filed'], '(?:filed|filings?|files)'],
        [['sourcing', 'sourced'], '(?:sourced|sourcing|sources)'],
        [['training', 'trained'], '(?:trained|trainings?)'],
        [['development', 'developing', 'developed'], '(?:develop(?:s|ed|ing|ment)?)'],
        [['implementation', 'implementing', 'implemented', 'implement'], '(?:implement(?:s|ed|ing|ation)?)'],
        [['maintenance', 'maintaining', 'maintained', 'maintain'], '(?:maintain(?:s|ed|ing)?|maintenance)'],
        [['processing', 'processed'], '(?:process(?:ed|ing|es)?)'],
        [['reconciliation', 'reconciling', 'reconciled'], '(?:reconcil(?:e|es|ed|ing|iations?))'],
        [['analysis', 'analysing', 'analyzing', 'analysed', 'analyzed'], '(?:analys(?:is|e|es|ed|ing)|analyz(?:e|es|ed|ing))'],
        [['planning', 'planned'], '(?:planned|planning|plans?)'],
        [['forecasting', 'forecast'], '(?:forecast(?:s|ed|ing)?)'],
        [['budgeting', 'budgeted'], '(?:budget(?:s|ed|ing)?)'],
        [['screening', 'screened'], '(?:screen(?:ed|ing|s)?)'],
        [['interviewing', 'interviewed'], '(?:interview(?:s|ed|ing)?)'],
        [['onboarding', 'onboarded'], '(?:on[\s\-]?board(?:ed|ing))'],
        [['shortlisting', 'shortlisted'], '(?:short[\s\-]?list(?:s|ed|ing)?)'],
        [['resolution', 'resolving', 'resolved'], '(?:resol(?:ve|ves|ved|ving|utions?))'],
        [['settlement', 'settling', 'settled'], '(?:settl(?:e|es|ed|ing|ements?))'],
        [['compliance', 'complying', 'complied', 'compliances'], '(?:compl(?:iances?|iant|ied|ying))'],
        [['administration', 'administering', 'administered'], '(?:administ(?:er|ers|ered|ering|ration))'],
        [['assessment', 'assessing', 'assessed'], '(?:assess(?:ed|es|ing|ments?)?)'],
        [['designing', 'designed'], '(?:design(?:s|ed|ing)?)'],
        [['drafting', 'drafted'], '(?:draft(?:s|ed|ing)?)'],
        [['auditing', 'audited'], '(?:audit(?:s|ed|ing)?)'],
        [['scheduling', 'scheduled'], '(?:schedul(?:e|es|ed|ing))'],
        [['procurement', 'procuring', 'procured', 'procure'], '(?:procur(?:e|es|ed|ing|ement))'],
        [['purchasing', 'purchased'], '(?:purchas(?:e|es|ed|ing))'],
        [['installation', 'installing', 'installed'], '(?:install(?:s|ed|ing|ations?)?)'],
        [['commissioning', 'commissioned'], '(?:commission(?:ed|ing))'],
        [['testing', 'tested'], '(?:tested|testing|tests)'],
        [['inspection', 'inspecting', 'inspected'], '(?:inspect(?:s|ed|ing|ions?)?)'],
        [['calibration', 'calibrating', 'calibrated'], '(?:calibrat(?:e|es|ed|ing|ions?))'],
        [['welding', 'welded', 'welder'], '(?:weld(?:s|ed|ing|ers?)?)'],
        [['manufacturing', 'manufactured', 'manufacture'], '(?:manufactur(?:e|es|ed|ing|ers?))'],
        [['monitoring', 'monitored', 'monitor'], '(?:monitor(?:s|ed|ing)?)'],
        [['reporting', 'reported'], '(?:report(?:s|ed|ing))'],
        [['labour', 'labor'], '(?:labou?rs?)'],
        [['law'], '(?:laws?)'],
        [['act'], '(?:acts?)'],
        [['tax'], '(?:tax(?:es|ation)?)'],
        [['programme', 'program'], '(?:program(?:me)?s?)'],
        [['centre', 'center'], '(?:cent(?:re|er)s?)'],
        [['organisation', 'organization', 'organisational', 'organizational'], '(?:organi[sz]ation(?:s|al)?)'],
        [['optimisation', 'optimization'], '(?:optimi[sz](?:e|es|ed|ing|ation))'],
    ];

    /** A term of ONE word changes form only when the action itself is the requirement ("recruitment", not "training"). */
    private const ALONE = ['hiring', 'hire', 'recruitment', 'recruiting', 'recruit', 'recruiter', 'negotiation', 'reconciliation', 'procurement',
        'onboarding', 'shortlisting', 'welding', 'calibration', 'labour', 'labor', 'organisation', 'organization'];
    /** "Hired in 2019", "recruited on contract": on its own, that is the candidate's own joining. */
    private const HIRE_ALONE = '(?:' . self::HIRED . '(?!\s+(?:in|on|at)\b)|hires?|hirings?|recruitments?|recruiting|recruiters?|recruits?)';
    /** Not actions: these never turn a term the other way round. */
    private const NOT_ACTIONS = ['labour', 'labor', 'law', 'act', 'tax', 'programme', 'program', 'centre', 'center', 'organisation', 'organization', 'organisational', 'organizational'];

    /** @var array<string, string>|null trigger word => its forms */
    private static ?array $map = null;
    /** @var array<string, string> compiled near-rule lists */
    private static array $lists = [];

    private static function map(): array
    {
        if (self::$map === null) {
            self::$map = [];
            foreach (self::FORMS as [$triggers, $re]) {
                foreach ($triggers as $t) {
                    self::$map[$t] = $re;
                    self::$map[$t . 's'] ??= $re; // "reconciliations", "recruiters"
                }
            }
        }
        return self::$map;
    }

    /** One term as a forgiving pattern: spaces, hyphens, "&", plurals, the forms of its words, and the other way round. */
    public static function pattern(string $term): string
    {
        $words = preg_split('/[\s\-_\/.]+/u', mb_strtolower(trim($term)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$words) {
            return preg_quote($term, '/');
        }
        $map = self::map();
        $n = count($words);
        if ($n === 1) {
            $w = $words[0];
            if (!in_array($w, self::ALONE, true)) {
                return Skills::loosePattern($term);
            }
            return self::map()[$w] === self::HIRE ? self::HIRE_ALONE : $map[$w];
        }
        $parts = [];
        foreach ($words as $i => $w) {
            // "and" and plurals exactly as before; only listed words change form.
            $parts[] = $map[$w] ?? ($w === 'and' || $w === '&' ? '(?:and|&)' : ($i === $n - 1 ? Skills::loosePattern($w) : preg_quote($w, '/')));
        }
        $straight = implode('[\s\-_\/.]*', $parts);
        $isAction = fn (string $w): bool => isset($map[$w]) && !in_array($w, self::NOT_ACTIONS, true);
        $first = $isAction($words[0]);
        $lastA = $isAction($words[$n - 1]);
        if ($first === $lastA) {
            return $straight; // no action in it, or one at both ends
        }
        $thingWords = $lastA ? array_slice($words, 0, -1) : array_slice($words, 1);
        while ($thingWords && in_array($thingWords[0], ['of', 'for', 'and', 'the', 'in', 'with', 'to'], true)) {
            array_shift($thingWords);
        }
        if (!$thingWords || mb_strlen(implode('', $thingWords)) < 2) {
            return $straight;
        }
        $m = count($thingWords);
        $thing = implode('[\s\-_\/.]*', array_map(fn ($w, $i) => $map[$w] ?? ($w === 'and' || $w === '&' ? '(?:and|&)' : ($i === $m - 1 ? Skills::loosePattern($w) : preg_quote($w, '/'))),
            $thingWords, array_keys($thingWords)));
        $action = $lastA ? $map[$words[$n - 1]] : $map[$words[0]];
        // The action, up to three words between, then the thing; or the thing straight before the action.
        return '(?:' . $straight . '|' . $action . '(?:[\s\-]+[\p{L}\p{N}&+\']+){0,3}?[\s\-]+' . $thing . '|' . $thing . '[\s\-]+' . $action . ')';
    }

    /** Some terms as one whole-word pattern, kept for the request. */
    private static function listPattern(array $terms): string
    {
        $key = md5(implode("\n", $terms));
        if (count(self::$lists) > 500) {
            self::$lists = [];
        }
        return self::$lists[$key] ??= '/(?<![\p{L}\p{N}])(' . implode('|', array_map(function (string $t): string {
            $w = mb_strtolower(trim($t));
            return self::map()[$w] ?? self::pattern($t); // beside a second word, a single action word may take any form
        }, $terms)) . ')(?![\p{L}\p{N}])/iu';
    }

    /**
     * The first place where a word of each list stands within NEAR words of the other, in one sentence or bullet.
     * @param list<array{a: list<string>, b: list<string>}> $rules
     * @return array{term: string, offset: int, near: true}|null
     */
    public static function near(string $text, array $rules): ?array
    {
        $best = null;
        foreach ($rules as $rule) {
            if (empty($rule['a']) || empty($rule['b'])) {
                continue;
            }
            if (!preg_match_all(self::listPattern($rule['b']), $text, $mb, PREG_OFFSET_CAPTURE)
                || !preg_match_all(self::listPattern($rule['a']), $text, $ma, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($mb[1] as [$bt, $bo]) {
                foreach ($ma[1] as [$at, $ao]) {
                    [$t1, $o1, $t2, $o2] = $ao < $bo ? [$at, $ao, $bt, $bo] : [$bt, $bo, $at, $ao];
                    $from = $o1 + strlen($t1);
                    if ($o2 < $from) {
                        continue; // the same words cannot prove both halves
                    }
                    if ($o2 - $from > 160) {
                        continue;
                    }
                    if ($best !== null && $o1 >= $best['offset']) {
                        continue;
                    }
                    if (self::sameSentence(substr($text, $from, $o2 - $from), $t2)) {
                        $best = ['term' => substr($text, $o1, $o2 + strlen($t2) - $o1), 'offset' => $o1, 'near' => true];
                    }
                }
            }
        }
        return $best;
    }

    /** Is what stands between two words short and inside one sentence or bullet? A line broken in mid-sentence is fine. */
    public static function sameSentence(string $between, string $next = ''): bool
    {
        if (preg_match('/\n\s*$/', $between) && preg_match('/^\p{Lu}/u', $next)) {
            return false; // the second word starts a new line with a capital: a new bullet
        }
        if (preg_match('/[.;!?](?:\s|$)|[•●▪■◆➢➤✓✔|]|\n\s*\n|\n\s*(?:[\p{Lu}\p{N}]|[\-*–])|\t{2,}/u', $between)) {
            return false;
        }
        return preg_match_all('/[\p{L}\p{N}]+/u', $between) <= self::NEAR;
    }

    /** Do these words, or these near rules, find anything in the text? Used to test a word before it is trusted. */
    public static function hits(string $text, array $terms, array $rules = []): bool
    {
        if ($terms) {
            $key = 'h' . md5(implode("\n", $terms));
            $re = self::$lists[$key] ??= '/(?<![\p{L}\p{N}])(?:' . implode('|', array_map(self::pattern(...), $terms)) . ')(?![\p{L}\p{N}])/iu';
            if (preg_match($re, $text)) {
                return true;
            }
        }
        return $rules && self::near($text, $rules) !== null;
    }
}
