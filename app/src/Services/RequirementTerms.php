<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Anthropic\Client;
use Eshcol\Ats\App;
use Eshcol\Ats\Audit;
use Eshcol\Ats\Secrets;

/**
 * Matching words for a position's requirements (Benjamin, 5 Dec 2026: "AI looks at a role, comes up with the
 * permutations and combinations for the keywords, a script matches them with incoming resumes, gives a score").
 *
 * 1. Claude reads the position once and writes, for each must-have and nice-to-have, the ways CVs in India actually
 *    say it: synonyms, abbreviations, spelling variants, the tasks that prove it ("GST returns (GSTR-1 and GSTR-3B)" =
 *    GST filing, GSTR-1, GSTR 3B, GST return filing, monthly GST...). About one Haiku call per position (₹1 or so).
 * 2. Plain code (Skills::locate) matches every CV against those words: free, instant, the same answer every time,
 *    with the line it found. Spaces, hyphens, "&"/"and" and plurals are forgiven by the matcher itself.
 * 3. Test on save: each requirement is counted against the CVs already on the position ("found in 52 of 77"); one
 *    found in none is flagged on the position page before it does harm.
 *
 * The words are kept by the requirement's wording (requirement_terms), so the same requirement on another position
 * reuses them. Words only rank; they never keep anyone off a position (screening review, 4 Dec 2026).
 */
final class RequirementTerms
{
    private const MAX_JD = 9000;
    public const MAX_TERMS = 30;

    public function __construct(private readonly App $app, private readonly ?Client $client = null)
    {
    }

    /** The position's must-haves and nice-to-haves: [value, kind]. */
    public function requirements(int $roleId): array
    {
        $rows = $this->app->db->all("SELECT value, kind FROM role_criteria WHERE role_id = ? AND kind IN ('must','nice') ORDER BY kind = 'must' DESC, sort, id", [$roleId]);
        // Claude's own requirements for the position (kind 'claude', 7 Dec 2026): its score counts one proven when
        // these words are in the CV, so they need words too. Skipped when worded the same as a must-have.
        $have = array_flip(array_map(fn ($r) => Skills::phraseKey((string) $r['value']), $rows));
        foreach ($this->app->db->all('SELECT text FROM role_requirements WHERE role_id = ? ORDER BY sort, id', [$roleId]) as $q) {
            $k = Skills::phraseKey((string) $q['text']);
            if (!isset($have[$k])) {
                $rows[] = ['value' => (string) $q['text'], 'kind' => 'claude'];
                $have[$k] = true;
            }
        }
        return $rows;
    }

    /** Requirements on this position that have no matching words yet. */
    public function missing(int $roleId): array
    {
        $skills = new Skills($this->app->db);
        return array_values(array_filter($this->requirements($roleId), fn ($r) => !$skills->wordsFor((string) $r['value'])));
    }

    /** Open client positions with a requirement that has no words yet (the scheduled job fills them, a few at a time). */
    public function rolesMissing(int $limit = 5): array
    {
        $out = [];
        foreach ($this->app->db->all("SELECT id FROM roles WHERE is_pool = 0 AND status IN ('open','on_hold','draft') ORDER BY id DESC") as $r) {
            if ($this->missing((int) $r['id'])) {
                $out[] = (int) $r['id'];
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /** The scheduled job: positions whose requirements have no words yet. One line for Scheduled jobs. */
    public function runMissing(int $max = 3): string
    {
        if (!$this->client && !CvReader::available($this->app)) {
            return '';
        }
        $done = [];
        foreach ($this->rolesMissing($max) as $roleId) {
            try {
                $n = $this->generate($roleId, false);
                $this->afterWords($roleId);
                $done[] = "position $roleId: $n";
            } catch (\RuntimeException $e) {
                if (str_starts_with($e->getMessage(), 'busy:') || str_starts_with($e->getMessage(), 'stop:')) {
                    break;
                }
                $done[] = "position $roleId: " . mb_substr($e->getMessage(), 0, 80);
            }
        }
        return $done ? 'matching words written for ' . implode('; ', $done) : '';
    }

    private function system(): string
    {
        return <<<'TXT'
You help a recruitment consultancy in Chennai, India, find candidates whose CVs show a job's requirements.

For each requirement of the position you write the words and short phrases a CV in India would actually contain when the person HAS that requirement. Plain code will search CVs for these exact words (case is ignored; spaces, hyphens and "&"/"and" are forgiven; a final "s" or "es" is forgiven), so:

- Write what people write in CVs, not job-description language. Include: the requirement's own short name; common synonyms; abbreviations and their full forms (BRS / bank reconciliation statement); the specific forms, returns, tools or tasks that prove it (for GST: GSTR-1, GSTR-3B, GSTR-9, GST return filing, GST filing, input tax credit, ITC reconciliation, e-way bill, e-invoicing); verb forms CVs use ("filed GST returns", "raised sales invoices", "invoice processing"); and common Indian CV spellings and misspellings ("reconcilation", "statuary payments", "return filling").
- Each term 1 to 5 words. Lower case. No punctuation except hyphens or slashes inside a word (gstr-3b, ap/ar).
- Every term must point to THIS requirement on its own. Never a word that also means something unrelated in a CV ("returns" alone, "billing" for a software role, "testing" alone for a quality role is fine only if the requirement is testing). Avoid single very common words ("accounts", "management", "office") unless they are the requirement itself.
- 8 to 30 terms per requirement. More for broad requirements, fewer for narrow ones.
- Write terms for every requirement given, in the same order, copying its wording exactly into "requirement".
TXT;
    }

    private function schema(): array
    {
        return ['type' => 'object', 'properties' => [
            'requirements' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'requirement' => ['type' => 'string'],
                'terms' => ['type' => 'array', 'items' => ['type' => 'string']],
            ], 'required' => ['requirement', 'terms'], 'additionalProperties' => false]],
        ], 'required' => ['requirements'], 'additionalProperties' => false];
    }

    /**
     * Asks Claude for the matching words of a position's requirements and keeps them. With $all false, only the
     * requirements without words yet. Returns how many requirements were given words.
     * @throws \RuntimeException "busy:" (try later), "stop:" (key, credit) or a plain error
     */
    public function generate(int $roleId, bool $all = true): int
    {
        $db = $this->app->db;
        $role = $db->one('SELECT * FROM roles WHERE id = ?', [$roleId]);
        if (!$role) {
            throw new \RuntimeException('The position is no longer there.');
        }
        $reqs = $all ? $this->requirements($roleId) : $this->missing($roleId);
        if (!$reqs) {
            return 0;
        }
        // The field's skills inventory first (5 Dec 2026): free, and the same words for the same skill everywhere.
        // Claude writes words only for requirements the inventory has nothing for (at least 3 wordings).
        $inv = new FieldInventory($this->app);
        $fromInventory = 0;
        foreach ($reqs as $i => $q) {
            $w = $inv->wordsForRole($role, (string) $q['value']);
            if (count($w) >= 3) {
                $this->save((string) $q['value'], $w, 'inventory', $roleId, null);
                unset($reqs[$i]);
                $fromInventory++;
            }
        }
        $reqs = array_values($reqs);
        if (!$reqs) {
            Audit::log('requirement_words', 'role', $roleId, ['requirements' => $fromInventory, 'from_inventory' => $fromInventory]);
            return $fromInventory;
        }
        if (!$this->client && !CvReader::available($this->app)) {
            throw new \RuntimeException('stop:No Claude API key. Add it in Settings › AI analysis.');
        }
        [$model, $priceIn, $priceOut] = CvReader::MODELS['haiku'];
        $client = $this->client ?? new Client(apiKey: (string) Secrets::get($this->app, 'anthropic_api_key'));
        $list = implode("\n", array_map(fn ($r, $i) => ($i + 1) . '. ' . $r['value'] . ($r['kind'] === 'nice' ? ' (nice to have)' : ''), $reqs, array_keys($reqs)));
        $user = "THE POSITION\nTitle: " . $role['title'] . "\n" . ($role['location'] ? 'Where: ' . $role['location'] . "\n" : '')
            . "\nJob description:\n" . mb_substr(trim((string) $role['jd_text']), 0, self::MAX_JD)
            . "\n\nTHE REQUIREMENTS\n$list\n\nWrite the CV words for each requirement.";
        $args = ['model' => $model, 'maxTokens' => 4000,
            'system' => [['type' => 'text', 'text' => $this->system(), 'cacheControl' => ['type' => 'ephemeral']]],
            'messages' => [['role' => 'user', 'content' => $user]],
            'outputConfig' => ['format' => ['type' => 'json_schema', 'schema' => $this->schema()]]];
        $t0 = microtime(true);
        try {
            $msg = AiLog::call($this->app, 'requirement_words', $model, fn () => $client->beta->messages->create(...$args));
        } catch (\Anthropic\Core\Exceptions\AuthenticationException) {
            throw new \RuntimeException('stop:Claude refused the API key. Check it in Settings › AI analysis.');
        } catch (\Anthropic\Core\Exceptions\PermissionDeniedException) {
            throw new \RuntimeException('stop:Claude refused: no access, or the account is out of credit.');
        } catch (\Anthropic\Core\Exceptions\RateLimitException) {
            throw new \RuntimeException('busy: Claude is busy or a spending limit is reached.');
        } catch (\Anthropic\Core\Exceptions\InternalServerException) {
            throw new \RuntimeException('busy: Claude is not available for a moment.');
        } catch (\Anthropic\Core\Exceptions\APIConnectionException) {
            throw new \RuntimeException('busy: could not reach Claude.');
        } catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
            throw new \RuntimeException('Claude returned an error: ' . mb_substr(FitAssessor::apiError($e), 0, 200));
        }
        CvReader::costOf($this->app, $msg->usage, $model, $priceIn, $priceOut, 1.0, 'requirement_words', $t0);
        $json = '';
        foreach ($msg->content as $block) {
            if ($block->type === 'text') {
                $json .= $block->text;
            }
        }
        $r = json_decode($json, true);
        if (!is_array($r) || !is_array($r['requirements'] ?? null)) {
            throw new \RuntimeException($msg->stopReason === 'max_tokens' ? 'The answer was cut short.' : 'Claude\'s answer could not be read.');
        }
        // Matched back by wording first, then by position in the list (Claude may tidy the wording).
        $byKey = [];
        foreach ($reqs as $i => $q) {
            $byKey[Skills::phraseKey((string) $q['value'])] = $i;
        }
        $n = 0;
        foreach (array_values($r['requirements']) as $j => $item) {
            $k = Skills::phraseKey((string) ($item['requirement'] ?? ''));
            $i = $byKey[$k] ?? ($j < count($reqs) ? $j : null);
            if ($i === null) {
                continue;
            }
            $terms = self::clean((array) ($item['terms'] ?? []));
            if (!$terms) {
                continue;
            }
            $this->save((string) $reqs[$i]['value'], $terms, 'ai', $roleId, (string) $msg->model);
            $n++;
        }
        Audit::log('requirement_words', 'role', $roleId, ['requirements' => $n + $fromInventory, 'from_inventory' => $fromInventory]);
        return $n + $fromInventory;
    }

    /** Tidies Claude's terms: lower case, 1 to 5 words, no empty or duplicate ones, at most MAX_TERMS. Pure: tested directly. */
    public static function clean(array $terms): array
    {
        $out = [];
        foreach ($terms as $t) {
            $t = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $t)));
            $t = trim((string) preg_replace('/[^\p{L}\p{N}\s\-\/&.+#]/u', '', $t));
            $words = $t === '' ? 0 : count(preg_split('/\s+/u', $t));
            if ($t === '' || mb_strlen($t) < 2 || $words > 5 || mb_strlen($t) > 60) {
                continue;
            }
            $out[$t] = true;
        }
        return array_slice(array_keys($out), 0, self::MAX_TERMS);
    }

    /** Keeps the words for a requirement (replacing what was there). */
    public function save(string $phrase, array $terms, string $source = 'ai', ?int $roleId = null, ?string $model = null): void
    {
        $key = Skills::phraseKey($phrase);
        if ($key === '') {
            return;
        }
        $this->app->db->run('INSERT INTO requirement_terms (phrase_key, phrase, terms, source, role_id, model, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE phrase = VALUES(phrase), terms = VALUES(terms), source = VALUES(source), role_id = VALUES(role_id), model = VALUES(model), updated_at = NOW()',
            [$key, mb_substr(trim($phrase), 0, 190), json_encode(array_values($terms), JSON_UNESCAPED_UNICODE), $source, $roleId, $model]);
        Skills::forgetRequirementTerms();
    }

    /** After new words: every application on the position is scored again, and the test on save is run and kept. */
    public function afterWords(int $roleId): void
    {
        $imp = new CandidateImporter($this->app);
        foreach ($this->app->db->all('SELECT id FROM applications WHERE role_id = ?', [$roleId]) as $a) {
            $imp->scoreApplication((int) $a['id']);
        }
        // Claude's scores too (7 Dec 2026): a must-have whose words are in the CV counts proven. Free.
        (new FitAssessor($this->app))->rescoreAll($roleId);
        $this->keepCoverage($roleId);
    }

    /** Runs the test on save and keeps the answer for the position page. */
    public function keepCoverage(int $roleId): array
    {
        $cov = $this->coverage($roleId);
        $this->app->db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)',
            ["req_cov_$roleId", json_encode(['at' => date('Y-m-d H:i:s'), 'rows' => $cov], JSON_UNESCAPED_UNICODE)]);
        return $cov;
    }

    /** The last test on save for a position: ['at' => ..., 'rows' => [...]] or null. */
    public static function lastCoverage(App $app, int $roleId): ?array
    {
        $v = json_decode((string) $app->setting("req_cov_$roleId"), true);
        return is_array($v) && isset($v['rows']) ? $v : null;
    }

    /**
     * Test on save: each must-have and nice-to-have counted against the readable CVs on the position.
     * @return list<array{value: string, kind: string, found: int, of: int, words: int}>
     */
    public function coverage(int $roleId, int $maxCvs = 400): array
    {
        $db = $this->app->db;
        $texts = [];
        foreach ($db->all("SELECT a.candidate_id FROM applications a WHERE a.role_id = ? ORDER BY a.id DESC LIMIT " . (int) $maxCvs, [$roleId]) as $a) {
            $t = (string) $db->col('SELECT text FROM cv_files WHERE candidate_id = ? AND text IS NOT NULL ORDER BY id DESC LIMIT 1', [$a['candidate_id']]);
            if (preg_match_all('/\p{L}/u', $t) >= 200) {
                $texts[] = $t;
            }
        }
        $skills = new Skills($db);
        $out = [];
        foreach ($this->requirements($roleId) as $r) {
            $found = 0;
            foreach ($texts as $t) {
                if ($skills->locate($t, (string) $r['value'])) {
                    $found++;
                }
            }
            $out[] = ['value' => (string) $r['value'], 'kind' => (string) $r['kind'], 'found' => $found, 'of' => count($texts), 'words' => count($skills->wordsFor((string) $r['value']))];
        }
        return $out;
    }
}
