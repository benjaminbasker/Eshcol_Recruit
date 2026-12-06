<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Anthropic\Client;
use Eshcol\Ats\App;
use Eshcol\Ats\Audit;
use Eshcol\Ats\Secrets;

/**
 * A skills inventory for every field (Benjamin, 5 Dec 2026: "Why only accounts? Can we do it for all existing and
 * future positions?" and "Can we have NQR files inside Recruit?").
 *
 * A field is one of Recruit's functions (Accounts, Tax & Audit; Admin & Office; Manufacturing, Plant & Maintenance...),
 * which every position already carries. Each night the job looks for fields that open positions are in and that have
 * no inventory yet (or 100 more CVs since the last one), and for each, by itself:
 *  1. Official files: lists the National Qualifications Register's sectors, Claude picks the sectors and then the
 *     qualifications that match the field's positions, and Recruit downloads those qualification files (PDF) and keeps
 *     them with their text. You can open them under Settings › Skills inventory.
 *  2. Claude (Haiku) reads the official files and 30 of our own CVs in the field and lists the skills: each with its
 *     parts, the ways Indian CVs write it, and a level hint.
 *  3. Plain code checks every wording against up to 600 of our CVs in the field. A wording is kept only if it is
 *     found in 3 or more of them, or it is in the official file. The rest is dropped (and shown, with its count).
 *     A wording under two skills stays with the first. Claude cannot add a word that no CV or official file has.
 * Positions then take matching words from their field's inventory first (RequirementTerms), Claude only for the rest.
 * What comes to you: only words that are in two fields' inventories, which you can take out of one.
 */
final class FieldInventory
{
    public const NQR = 'https://www.nqr.gov.in';
    public const MIN_CVS = 3;
    public const SAMPLE_CVS = 30;
    public const CHECK_CVS = 600;
    public const REFRESH_AFTER_CVS = 100;
    public const MAX_FILES = 4;
    /** Room for Claude's pick of sectors and qualifications: 500 was cut short on live (5 Dec 2026); only what is used is paid for. */
    public const PICK_TOKENS = 2000;
    public const MIN_FIELD_CVS = 10;
    private const FILE_CHARS = 18000;
    private const CV_CHARS = 2200;

    /** @var callable|null replaces the web in tests: fn(string $url, ?array $post): string */
    public $http = null;
    /** @var callable|null replaces Claude in tests: fn(string $purpose, string $user): array */
    public $asker = null;

    private string $jar = '';

    public function __construct(private readonly App $app, private readonly ?Client $client = null)
    {
    }

    // ---------------------------------------------------------------- which fields

    /** The fields open positions are in: code => name. */
    public function fieldsInUse(): array
    {
        $codes = [];
        foreach ($this->app->db->all("SELECT id, function_codes FROM roles WHERE is_pool = 0 AND status IN ('open','on_hold','draft')") as $r) {
            foreach ($this->roleFields($r) as $c) {
                $codes[$c] = true;
            }
        }
        if (!$codes) {
            return [];
        }
        $in = implode(',', array_fill(0, count($codes), '?'));
        return array_column($this->app->db->all("SELECT code, name FROM functions WHERE code IN ($in) ORDER BY sort", array_keys($codes)), 'name', 'code');
    }

    /**
     * A position's fields: the ones set on it, or else the field most of its applicants are in (5 or more applicants,
     * at least 40% of them), so a position without a field set still gets an inventory.
     */
    public function roleFields(array $role): array
    {
        $codes = array_values(array_filter(array_map(fn ($c) => strtoupper(trim($c)), explode(',', (string) ($role['function_codes'] ?? ''))), fn ($c) => $c !== ''));
        if ($codes || empty($role['id'])) {
            return $codes;
        }
        $rows = $this->app->db->all('SELECT cc.function_code, COUNT(DISTINCT a.candidate_id) AS n FROM applications a JOIN candidate_categories cc ON cc.candidate_id = a.candidate_id AND cc.is_current = 1
            WHERE a.role_id = ? GROUP BY cc.function_code ORDER BY n DESC', [(int) $role['id']]);
        $total = array_sum(array_column($rows, 'n'));
        return $rows && $total >= 5 && (int) $rows[0]['n'] >= 0.4 * $total ? [(string) $rows[0]['function_code']] : [];
    }

    public function cvsInField(string $code): int
    {
        return (int) $this->app->db->col('SELECT COUNT(DISTINCT candidate_id) FROM candidate_categories WHERE is_current = 1 AND function_code = ?', [$code]);
    }

    /** Fields to build tonight: in use and never built, 100 more CVs since the last build, or the official files failed last time (tried again next night). */
    public function due(): array
    {
        $out = [];
        foreach ($this->fieldsInUse() as $code => $name) {
            $run = $this->app->db->one('SELECT * FROM field_inventory_runs WHERE function_code = ?', [$code]);
            $n = $this->cvsInField($code);
            if (!$run || ($run['status'] !== 'done' && strtotime((string) $run['last_run_at']) < time() - 6 * 86400)
                || ($run['status'] === 'done' && $n >= (int) $run['cvs_in_field'] + self::REFRESH_AFTER_CVS)
                || ($run['status'] === 'done' && (int) $run['nqr_files'] === 0 && str_contains((string) $run['message'], 'Official files:')
                    && strtotime((string) $run['last_run_at']) < time() - 20 * 3600)) {
                $out[$code] = $name;
            }
        }
        return $out;
    }

    /** The nightly job: up to $max fields. One line for Scheduled jobs. */
    public function runDue(int $max = 2): string
    {
        if (!$this->client && !$this->asker && !CvReader::available($this->app)) {
            return '';
        }
        $done = [];
        foreach (array_slice($this->due(), 0, $max, true) as $code => $name) {
            try {
                $done[] = $name . ': ' . $this->build($code);
            } catch (\RuntimeException $e) {
                if (str_starts_with($e->getMessage(), 'busy:') || str_starts_with($e->getMessage(), 'stop:')) {
                    break;
                }
                $this->saveRun($code, 'failed', ['message' => mb_substr($e->getMessage(), 0, 500)]);
                $done[] = $name . ': ' . mb_substr($e->getMessage(), 0, 100);
            }
        }
        return $done ? 'skills inventory ' . implode('; ', $done) : '';
    }

    // ---------------------------------------------------------------- the official files (nqr.gov.in)

    private function get(string $url, ?array $post = null): string
    {
        if ($this->http) {
            return (string) ($this->http)($url, $post);
        }
        if ($this->jar === '') {
            $this->jar = (string) tempnam(sys_get_temp_dir(), 'nqr');
        }
        $ch = curl_init($url);
        $headers = ['Accept: text/html,application/pdf,*/*'];
        if ($post !== null) {
            $headers[] = 'X-Requested-With: XMLHttpRequest';
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; EshcolRecruit/1.0)',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || $code >= 400) {
            throw new \RuntimeException("The official register did not answer ($code).");
        }
        return $body;
    }

    /**
     * The register's sectors: id => name. Pure parsing: tested directly. Each sector is linked twice on the home page:
     * a named link in the list, and a picture card with no text. The card must not blank the name (it did on live,
     * 5 Dec 2026: Claude was shown 59 sectors with no names).
     */
    public static function parseSectors(string $html): array
    {
        preg_match_all('#qualifications-search/(\d+)"\s*>([^<]*)<#u', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $name = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($x[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($name !== '' && empty($out[(int) $x[1]])) {
                $out[(int) $x[1]] = $name;
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- the local catalogue (update 096)

    public const CATALOGUE_DAYS = 30;

    /** The local catalogue can be used: every sector has been read at least once. */
    public function catalogueReady(): bool
    {
        $db = $this->app->db;
        return (int) $db->col('SELECT COUNT(*) FROM nqr_sectors') > 0 && !$db->col('SELECT 1 FROM nqr_sectors WHERE refreshed_at IS NULL LIMIT 1');
    }

    /** Anything to read: the sector list is missing or a month old, or a sector was not read for a month. */
    public function catalogueDue(): bool
    {
        $db = $this->app->db;
        $listed = $db->col('SELECT MAX(listed_at) FROM nqr_sectors');
        if (!$listed || strtotime((string) $listed) < time() - self::CATALOGUE_DAYS * 86400) {
            return true;
        }
        return (bool) $db->col('SELECT 1 FROM nqr_sectors WHERE refreshed_at IS NULL OR refreshed_at < NOW() - INTERVAL ' . self::CATALOGUE_DAYS . ' DAY LIMIT 1');
    }

    /**
     * One scheduled run's share of the catalogue: the sector list when due, then the sectors read longest ago, until
     * $seconds are used (a sector takes about 5 seconds; all 59 about 5 minutes, so a few runs). One line for Scheduled jobs.
     */
    public function refreshCatalogue(int $seconds = 60): string
    {
        $t0 = microtime(true);
        $db = $this->app->db;
        $out = [];
        $listed = $db->col('SELECT MAX(listed_at) FROM nqr_sectors');
        if (!$listed || strtotime((string) $listed) < time() - self::CATALOGUE_DAYS * 86400) {
            $sectors = self::parseSectors($this->get(self::NQR . '/'));
            if (!$sectors) {
                throw new \RuntimeException('The official register\'s sectors could not be read.');
            }
            $now = date('Y-m-d H:i:s');
            foreach ($sectors as $id => $name) {
                $db->run('INSERT INTO nqr_sectors (id, name, listed_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), listed_at = VALUES(listed_at)', [$id, mb_substr($name, 0, 120), $now]);
            }
            $gone = array_diff(array_map('intval', array_column($db->all('SELECT id FROM nqr_sectors'), 'id')), array_keys($sectors));
            foreach ($gone as $id) {
                $db->run('DELETE FROM nqr_catalogue WHERE sector_id = ?', [$id]);
                $db->run('DELETE FROM nqr_sectors WHERE id = ?', [$id]);
            }
            $out[] = count($sectors) . ' sectors listed';
        }
        $done = 0;
        $quals = 0;
        foreach ($db->all('SELECT id, name FROM nqr_sectors WHERE refreshed_at IS NULL OR refreshed_at < NOW() - INTERVAL ' . self::CATALOGUE_DAYS . ' DAY ORDER BY refreshed_at IS NOT NULL, refreshed_at, id') as $s) {
            if (microtime(true) - $t0 > $seconds) {
                break;
            }
            $start = date('Y-m-d H:i:s');
            try {
                $list = $this->sectorQualifications((int) $s['id']);
            } catch (\RuntimeException $e) {
                $db->run('UPDATE nqr_sectors SET error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 255), $s['id']]);
                $out[] = $s['name'] . ': ' . $e->getMessage();
                break; // the register is not answering: try again next run
            }
            foreach ($list as $qid => $q) {
                $db->run('INSERT INTO nqr_catalogue (nqr_id, sector_id, title, level, seen_at) VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE title = VALUES(title), level = VALUES(level), seen_at = VALUES(seen_at)', [$qid, $s['id'], mb_substr($q['title'], 0, 255), $q['level'], $start]);
            }
            if ($list) { // an empty answer may be a hiccup: keep what we had
                $db->run('DELETE FROM nqr_catalogue WHERE sector_id = ? AND seen_at < ?', [$s['id'], $start]);
            }
            $n = (int) $db->col('SELECT COUNT(*) FROM nqr_catalogue WHERE sector_id = ?', [$s['id']]);
            $db->run('UPDATE nqr_sectors SET qualifications = ?, refreshed_at = NOW(), error = NULL WHERE id = ?', [$n, $s['id']]);
            $done++;
            $quals += count($list);
        }
        if ($done) {
            $left = (int) $db->col('SELECT COUNT(*) FROM nqr_sectors WHERE refreshed_at IS NULL OR refreshed_at < NOW() - INTERVAL ' . self::CATALOGUE_DAYS . ' DAY');
            $out[] = "$done sector(s) read, $quals qualifications" . ($left ? ", $left sector(s) left" : ', catalogue up to date');
        }
        return $out ? 'NQR catalogue: ' . implode('; ', $out) : '';
    }

    /** The catalogue's state for Settings: sectors, qualifications, last read, sectors still to read. */
    public function catalogueSummary(): array
    {
        $db = $this->app->db;
        return [
            'sectors' => (int) $db->col('SELECT COUNT(*) FROM nqr_sectors'),
            'read' => (int) $db->col('SELECT COUNT(*) FROM nqr_sectors WHERE refreshed_at IS NOT NULL'),
            'qualifications' => (int) $db->col('SELECT COUNT(DISTINCT nqr_id) FROM nqr_catalogue'),
            'last' => $db->col('SELECT MAX(refreshed_at) FROM nqr_sectors'),
            'files' => (int) $db->col("SELECT COUNT(*) FROM nqr_files WHERE status = 'fetched'"),
        ];
    }

    /** Search the catalogue by words in the title (every word must be in it). With the kept file, if there is one. */
    public function searchCatalogue(string $q, int $limit = 60): array
    {
        $words = array_slice(array_values(array_filter(preg_split('/\s+/u', trim($q)) ?: [], fn ($w) => mb_strlen($w) >= 2)), 0, 6);
        if (!$words) {
            return [];
        }
        $where = implode(' AND ', array_fill(0, count($words), 'c.title LIKE ?'));
        return $this->app->db->all("SELECT c.nqr_id, c.title, c.level, s.name AS sector, f.id AS file_id, f.status AS file_status
            FROM nqr_catalogue c JOIN nqr_sectors s ON s.id = c.sector_id LEFT JOIN nqr_files f ON f.nqr_id = c.nqr_id
            WHERE $where ORDER BY c.title, s.name LIMIT " . (int) $limit, array_map(fn ($w) => '%' . addcslashes($w, '%_\\') . '%', $words));
    }

    /** The qualification cards in a list: id => [title, level]. Pure parsing: tested directly. */
    public static function parseCards(string $html): array
    {
        $out = [];
        foreach (preg_split('#<a\s+href="[^"]*/qualifications/#', $html) ?: [] as $i => $chunk) {
            if ($i === 0 || !preg_match('#^(\d+)"#', $chunk, $id)) {
                continue;
            }
            $title = preg_match('#<h5[^>]*>\s*([^<]+?)\s*</h5>#u', $chunk, $t) ? html_entity_decode($t[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
            $level = preg_match('#Level\s*([0-9.]+)#', $chunk, $l) ? $l[1] : null;
            if ($title !== '') {
                $out[(int) $id[1]] = ['title' => preg_replace('/\s+/u', ' ', $title), 'level' => $level];
            }
        }
        return $out;
    }

    /** One sector's qualifications: id => [title, level]. */
    public function sectorQualifications(int $sectorId): array
    {
        $page = $this->get(self::NQR . '/qualifications-search/' . $sectorId);
        $token = preg_match('#name="_token"\s+value="([^"]+)"#', $page, $t) ? $t[1] : '';
        preg_match_all('#name="qualificationids"[^>]*?value="([0-9,]+)"#s', $page, $ids);
        $all = [];
        foreach ($ids[1] ?? [] as $list) {
            foreach (explode(',', $list) as $n) {
                $all[(int) $n] = true;
            }
        }
        if (!$token || !$all) {
            return [];
        }
        $out = [];
        $next = '';
        for ($i = 0; $i < 40; $i++) { // 27 a page; the largest sector had 234 (5 Dec 2026)
            $html = $this->get(self::NQR . '/filter-search/loadmore', ['id' => $next, '_token' => $token, 'qualificationidsArrayIds' => implode(',', array_keys($all))]);
            $out += self::parseCards($html);
            $n = self::parseNextPage($html);
            if ($n === null || $n === $next || count($out) >= count($all)) {
                break;
            }
            $next = $n;
        }
        return $out;
    }

    /**
     * The "View More" link's next-page id, or null on the last page. Pure parsing: tested directly. The register writes
     * data-id before id; reading only the other order stopped every sector at its first 27 (found 5 Dec 2026).
     */
    public static function parseNextPage(string $html): ?string
    {
        if (!preg_match('#<a\b[^>]*\bid="load_more_list"[^>]*>#', $html, $a)) {
            return null;
        }
        return preg_match('#\bdata-id="(\d+)"#', $a[0], $d) ? $d[1] : null;
    }

    /** The qualification file's PDF address on its page. Pure parsing: tested directly. */
    public static function parsePdfLink(string $html): ?string
    {
        if (preg_match('#href="(https://www\.nqr\.gov\.in/qualification/file/[^"]+\.pdf)"#i', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return null;
    }

    /** Downloads and reads one qualification file, kept in storage. Returns the nqr_files row. */
    public function fetchFile(int $nqrId, string $title, ?string $level, string $sector, string $code): array
    {
        $db = $this->app->db;
        $row = $db->one('SELECT * FROM nqr_files WHERE nqr_id = ?', [$nqrId]);
        if (!$row) {
            $db->insert('nqr_files', ['nqr_id' => $nqrId, 'sector' => mb_substr($sector, 0, 120), 'title' => mb_substr($title, 0, 255), 'level' => $level,
                'page_url' => self::NQR . '/qualifications/' . $nqrId, 'function_codes' => $code]);
            $row = $db->one('SELECT * FROM nqr_files WHERE nqr_id = ?', [$nqrId]);
        } elseif (!in_array($code, explode(',', (string) $row['function_codes']), true)) {
            $db->run('UPDATE nqr_files SET function_codes = ? WHERE id = ?', [trim($row['function_codes'] . ',' . $code, ','), $row['id']]);
        }
        if ($row['status'] === 'fetched' && $row['pages_text']) {
            return $db->one('SELECT * FROM nqr_files WHERE id = ?', [$row['id']]);
        }
        try {
            $pdfUrl = self::parsePdfLink($this->get(self::NQR . '/qualifications/' . $nqrId));
            if (!$pdfUrl) {
                throw new \RuntimeException('No qualification file on its page.');
            }
            $pdf = $this->get($pdfUrl);
            if (!str_starts_with($pdf, '%PDF')) {
                throw new \RuntimeException('The file is not a PDF.');
            }
            $dir = 'nqr';
            if (!is_dir($this->app->storage($dir))) {
                @mkdir($this->app->storage($dir), 0750, true);
            }
            $rel = $dir . '/nqr-' . $nqrId . '.pdf';
            file_put_contents($this->app->storage($rel), $pdf);
            $text = self::tidyText((new \Smalot\PdfParser\Parser())->parseContent($pdf)->getText());
            $db->update('nqr_files', ['pdf_url' => mb_substr($pdfUrl, 0, 500), 'file_path' => $rel, 'pages_text' => $text, 'status' => 'fetched', 'error' => null, 'fetched_at' => date('Y-m-d H:i:s')], (int) $row['id']);
        } catch (\Throwable $e) {
            $db->update('nqr_files', ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 255)], (int) $row['id']);
        }
        return $db->one('SELECT * FROM nqr_files WHERE id = ?', [$row['id']]);
    }

    /** The PDF's text without table-of-contents dot leaders and repeated spaces. Pure: tested directly. */
    public static function tidyText(string $t): string
    {
        $t = (string) preg_replace('/\.{4,}\s*\d*/u', ' ', $t);
        $t = (string) preg_replace('/[ \t]+/u', ' ', $t);
        $t = (string) preg_replace('/\n\s*\n+/u', "\n", $t);
        return trim(mb_substr($t, 0, 200000));
    }

    /** Claude picks the official qualifications for the field, then they are downloaded. Returns the fetched rows. */
    public function officialFiles(string $code, string $name, array $titles): array
    {
        $db = $this->app->db;
        $have = $db->all("SELECT * FROM nqr_files WHERE FIND_IN_SET(?, function_codes) AND status = 'fetched'", [$code]);
        if ($have) {
            return $have;
        }
        // The local catalogue once every sector has been read (update 096); until then the register itself.
        $local = $this->catalogueReady();
        $sectors = $local ? array_column($db->all('SELECT id, name FROM nqr_sectors ORDER BY name'), 'name', 'id') : self::parseSectors($this->get(self::NQR . '/'));
        if (!$sectors) {
            throw new \RuntimeException('The official register\'s sectors could not be read.');
        }
        $hint = (string) $db->col('SELECT hint FROM functions WHERE code = ?', [$code]);
        $pickS = $this->ask('nqr_sectors', "Field: $name ($hint)\nPositions in this field: " . implode('; ', $titles)
            . "\n\nSectors of India's National Qualifications Register (id: name):\n" . implode("\n", array_map(fn ($k, $v) => "$k: $v", array_keys($sectors), $sectors))
            . "\n\nPick the 1 to 3 sectors whose qualifications best describe the skills of people in these positions. Answer with their ids only, at most 3.",
            ['type' => 'object', 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'integer']]], 'required' => ['ids'], 'additionalProperties' => false], self::PICK_TOKENS);
        $quals = [];
        foreach (array_slice(array_values(array_filter((array) ($pickS['ids'] ?? []), fn ($i) => isset($sectors[(int) $i]))), 0, 3) as $sid) {
            $list = $local
                ? array_column(array_map(fn ($r) => ['id' => (int) $r['nqr_id'], 'title' => $r['title'], 'level' => $r['level']], $db->all('SELECT nqr_id, title, level FROM nqr_catalogue WHERE sector_id = ? ORDER BY title', [(int) $sid])), null, 'id')
                : $this->sectorQualifications((int) $sid);
            foreach ($list as $qid => $q) {
                $quals[$qid] = $q + ['sector' => $sectors[(int) $sid]];
            }
        }
        if (!$quals) {
            return [];
        }
        $pickQ = $this->ask('nqr_qualifications', "Field: $name ($hint)\nPositions in this field: " . implode('; ', $titles)
            . "\n\nQualifications (id: title, NSQF level, sector):\n" . implode("\n", array_map(fn ($k, $q) => "$k: {$q['title']}, level " . ($q['level'] ?? '?') . ", {$q['sector']}", array_keys($quals), $quals))
            . "\n\nPick up to " . self::MAX_FILES . " qualifications whose skills are closest to these positions (the work itself, at a similar level). None if nothing fits. Answer with their ids only, at most " . self::MAX_FILES . ".",
            ['type' => 'object', 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'integer']]], 'required' => ['ids'], 'additionalProperties' => false], self::PICK_TOKENS);
        $out = [];
        foreach (array_slice(array_values(array_filter((array) ($pickQ['ids'] ?? []), fn ($i) => isset($quals[(int) $i]))), 0, self::MAX_FILES) as $qid) {
            $q = $quals[(int) $qid];
            $row = $this->fetchFile((int) $qid, $q['title'], $q['level'], $q['sector'], $code);
            if ($row['status'] === 'fetched') {
                $out[] = $row;
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- building the inventory

    /** Up to $n CV texts of people in the field, newest first. */
    public function fieldCvs(string $code, int $n): array
    {
        $db = $this->app->db;
        $texts = [];
        foreach ($db->all('SELECT cc.candidate_id FROM candidate_categories cc WHERE cc.is_current = 1 AND cc.function_code = ? GROUP BY cc.candidate_id ORDER BY MAX(cc.id) DESC LIMIT ' . (int) ($n * 2), [$code]) as $r) {
            $t = (string) $db->col('SELECT text FROM cv_files WHERE candidate_id = ? AND text IS NOT NULL ORDER BY id DESC LIMIT 1', [$r['candidate_id']]);
            if (preg_match_all('/\p{L}/u', $t) >= 200) {
                $texts[] = $t;
                if (count($texts) >= $n) {
                    break;
                }
            }
        }
        return $texts;
    }

    private function system(): string
    {
        return <<<'TXT'
You build a skills inventory for one field of work, for a recruitment consultancy in Chennai, India. Plain code will use it to find candidates whose CVs show each skill, so it must be in the language Indian CVs really use.

You get official qualification files for the field (India's National Qualifications Register; they describe the tasks) and a sample of real CVs from the field. List the field's skills:

- 15 to 40 skills: the tasks, tools, laws/forms and specialist knowledge of the field (for accounts: GST compliance, TDS, bank reconciliation, Tally, accounts payable, payroll, statutory audit...). No soft skills (communication, teamwork, leadership), no qualifications or degrees, no job titles.
- skill: a short name, as a CV would say it.
- parts: the specific sub-tasks, forms, returns or tools that make it up (GSTR-1, GSTR-3B, e-way bill, input tax credit).
- terms: 8 to 30 words or short phrases (1 to 5 words, lower case) that a CV contains when the person has the skill: the skill's own name, the parts, abbreviations and full forms (brs / bank reconciliation statement), verb forms CVs use ("filed gst returns", "prepared brs"), and common Indian CV spellings and misspellings. Every term must point to this skill on its own: never a single common word ("accounts", "office", "returns", "management") or a word that means something else in another context.
- level_hint: the words in a CV that show the person did it themselves, assisted, or supervised it (one short line).
- from_official: true if the official files cover this skill.

Use the CVs to learn how people in India actually write. Copy nothing personal from them.
TXT;
    }

    private function schema(): array
    {
        return ['type' => 'object', 'properties' => [
            'skills' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'skill' => ['type' => 'string'], 'parts' => ['type' => 'array', 'items' => ['type' => 'string']],
                'terms' => ['type' => 'array', 'items' => ['type' => 'string']], 'level_hint' => ['type' => 'string'], 'from_official' => ['type' => 'boolean'],
            ], 'required' => ['skill', 'parts', 'terms', 'level_hint', 'from_official'], 'additionalProperties' => false]],
        ], 'required' => ['skills'], 'additionalProperties' => false];
    }

    /** One Claude call with a JSON answer. @throws \RuntimeException "busy:", "stop:" or plain */
    private function ask(string $purpose, string $user, array $schema, int $maxTokens, ?string $system = null): array
    {
        if ($this->asker) {
            return (array) ($this->asker)($purpose, $user);
        }
        if (!$this->client && !CvReader::available($this->app)) {
            throw new \RuntimeException('stop:No Claude API key. Add it in Settings › AI analysis.');
        }
        [$model, $priceIn, $priceOut] = CvReader::MODELS['haiku'];
        $client = $this->client ?? new Client(apiKey: (string) Secrets::get($this->app, 'anthropic_api_key'));
        $args = ['model' => $model, 'maxTokens' => $maxTokens, 'messages' => [['role' => 'user', 'content' => $user]],
            'outputConfig' => ['format' => ['type' => 'json_schema', 'schema' => $schema]]];
        if ($system !== null) {
            $args['system'] = [['type' => 'text', 'text' => $system]];
        }
        $t0 = microtime(true);
        try {
            $msg = AiLog::call($this->app, $purpose, $model, fn () => $client->beta->messages->create(...$args));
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
        CvReader::costOf($this->app, $msg->usage, $model, $priceIn, $priceOut, 1.0, $purpose, $t0);
        $json = '';
        foreach ($msg->content as $block) {
            if ($block->type === 'text') {
                $json .= $block->text;
            }
        }
        $r = json_decode($json, true);
        if (!is_array($r)) {
            throw new \RuntimeException($msg->stopReason === 'max_tokens' ? 'The answer was cut short.' : 'Claude\'s answer could not be read.');
        }
        return $r;
    }

    /** A whole-word, forgiving pattern for one term (the same rules as requirement words). */
    public static function pattern(string $term): string
    {
        return '/(?<![\p{L}\p{N}])(' . Skills::loosePattern($term) . ')(?![\p{L}\p{N}])/iu';
    }

    /**
     * Keeps only wordings that are real: found in MIN_CVS or more CVs, or in an official file. A wording under two
     * skills stays with the first. Pure: tested directly.
     * @param list<array{skill:string, parts:list<string>, terms:list<string>, level_hint:string, from_official:bool}> $skills
     * @param list<string> $cvs @param string $official the official files' text @param list<string> $takenOut
     * @return list<array{skill:string, key:string, parts:list<string>, terms:list<string>, dropped:array<string,int>, hits:array<string,int>, level_hint:string, sources:string}>
     */
    public static function verify(array $skills, array $cvs, string $official, array $takenOut = []): array
    {
        $seen = [];
        $out = [];
        $out_keys = [];
        $taken = array_flip(array_map('mb_strtolower', $takenOut));
        foreach ($skills as $s) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($s['skill'] ?? '')));
            $key = Skills::phraseKey($name);
            if ($key === '' || isset($out_keys[$key])) {
                continue;
            }
            $cands = RequirementTerms::clean(array_merge([$name], (array) ($s['parts'] ?? []), (array) ($s['terms'] ?? [])));
            $kept = $dropped = $hits = [];
            $fromCv = $fromOfficial = false;
            foreach ($cands as $t) {
                if (isset($seen[$t]) || isset($taken[$t])) {
                    continue;
                }
                $re = self::pattern($t);
                $n = 0;
                foreach ($cvs as $cv) {
                    if (preg_match($re, $cv)) {
                        $n++;
                    }
                }
                $inOfficial = $official !== '' && preg_match($re, $official) === 1;
                if ($n >= self::MIN_CVS || $inOfficial) {
                    $kept[] = $t;
                    $hits[$t] = $n;
                    $seen[$t] = true;
                    $fromCv = $fromCv || $n >= self::MIN_CVS;
                    $fromOfficial = $fromOfficial || $inOfficial;
                } else {
                    $dropped[$t] = $n;
                }
            }
            if (!$kept) {
                continue;
            }
            $out_keys[$key] = true;
            $parts = array_values(array_filter(RequirementTerms::clean((array) ($s['parts'] ?? [])), fn ($p) => in_array($p, $kept, true)));
            $out[] = ['skill' => mb_substr($name, 0, 190), 'key' => $key, 'parts' => $parts, 'terms' => $kept, 'dropped' => $dropped, 'hits' => $hits,
                'level_hint' => mb_substr(trim((string) ($s['level_hint'] ?? '')), 0, 255), 'sources' => implode(',', array_filter([$fromOfficial ? 'nqr' : '', $fromCv ? 'cv' : '', 'ai']))];
        }
        return $out;
    }

    /** Builds (or rebuilds) one field's inventory. Returns a short line. @throws \RuntimeException */
    public function build(string $code): string
    {
        $db = $this->app->db;
        $name = (string) $db->col('SELECT name FROM functions WHERE code = ?', [$code]);
        if ($name === '') {
            throw new \RuntimeException('Unknown field.');
        }
        $inField = $this->cvsInField($code);
        $cvs = $this->fieldCvs($code, self::CHECK_CVS);
        if (count($cvs) < self::MIN_FIELD_CVS) {
            $this->saveRun($code, 'no_cvs', ['cvs_in_field' => $inField, 'message' => 'Fewer than ' . self::MIN_FIELD_CVS . ' CVs in this field yet.']);
            return 'waiting for CVs';
        }
        $titles = [];
        foreach ($db->all("SELECT id, title, function_codes FROM roles WHERE is_pool = 0 AND status IN ('open','on_hold','draft','filled') ORDER BY id DESC LIMIT 200") as $r) {
            if (in_array($code, $this->roleFields($r), true) && count($titles) < 12) {
                $titles[$r['title']] = true;
            }
        }
        $titles = array_keys($titles);
        $nqrNote = '';
        try {
            $files = $this->officialFiles($code, $name, $titles);
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'busy:') || str_starts_with($e->getMessage(), 'stop:')) {
                throw $e;
            }
            $files = [];
            $nqrNote = ' Official files: ' . $e->getMessage();
        }
        $official = implode("\n\n", array_map(fn ($f) => (string) $f['pages_text'], $files));
        $sample = array_slice($cvs, 0, self::SAMPLE_CVS);
        $user = "FIELD: $name\nPositions: " . implode('; ', $titles) . "\n\n"
            . ($files ? implode("\n\n", array_map(fn ($f) => "OFFICIAL QUALIFICATION FILE: {$f['title']} (NSQF level {$f['level']})\n" . mb_substr((string) $f['pages_text'], 0, self::FILE_CHARS), $files)) : 'No official files for this field.')
            . "\n\nSAMPLE CVS FROM THE FIELD\n" . implode("\n\n---\n\n", array_map(fn ($t) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $t)), 0, self::CV_CHARS), $sample))
            . "\n\nList the field's skills.";
        $r = $this->ask('field_inventory', $user, $this->schema(), 16000, $this->system());
        $takenOut = [];
        foreach ($db->all('SELECT taken_out FROM field_skills WHERE function_code = ? AND taken_out IS NOT NULL', [$code]) as $t) {
            $takenOut = array_merge($takenOut, (array) json_decode((string) $t['taken_out'], true));
        }
        $skills = self::verify((array) ($r['skills'] ?? []), $cvs, $official, $takenOut);
        if (!$skills) {
            throw new \RuntimeException('No skill was found in our CVs.');
        }
        $db->tx(function () use ($db, $code, $skills, $takenOut) {
            $db->run('DELETE FROM field_skills WHERE function_code = ?', [$code]);
            foreach ($skills as $i => $s) {
                $db->insert('field_skills', ['function_code' => $code, 'skill_key' => $s['key'], 'skill' => $s['skill'],
                    'parts' => json_encode($s['parts'], JSON_UNESCAPED_UNICODE), 'terms' => json_encode($s['terms'], JSON_UNESCAPED_UNICODE),
                    'dropped' => json_encode($s['dropped'], JSON_UNESCAPED_UNICODE), 'cv_hits' => json_encode($s['hits'], JSON_UNESCAPED_UNICODE),
                    'level_hint' => $s['level_hint'] ?: null, 'sources' => $s['sources'],
                    'taken_out' => $i === 0 && $takenOut ? json_encode(array_values(array_unique($takenOut)), JSON_UNESCAPED_UNICODE) : null,
                    'updated_at' => date('Y-m-d H:i:s')]);
            }
        });
        self::$cache = null;
        $terms = array_sum(array_map(fn ($s) => count($s['terms']), $skills));
        $this->saveRun($code, 'done', ['nqr_files' => count($files), 'skills' => count($skills), 'terms' => $terms, 'cvs_checked' => count($cvs), 'cvs_in_field' => $inField,
            'message' => trim(count($files) . ' official file(s).' . $nqrNote)]);
        Audit::log('field_inventory', 'function', null, ['field' => $code, 'skills' => count($skills), 'terms' => $terms, 'files' => count($files)]);
        return count($skills) . " skills, $terms wordings, " . count($files) . ' official file(s)';
    }

    private function saveRun(string $code, string $status, array $f): void
    {
        $f += ['nqr_files' => 0, 'skills' => 0, 'terms' => 0, 'cvs_checked' => 0, 'cvs_in_field' => 0, 'message' => null];
        $this->app->db->run('INSERT INTO field_inventory_runs (function_code, status, nqr_files, skills, terms, cvs_checked, cvs_in_field, message, last_run_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE status = VALUES(status), nqr_files = VALUES(nqr_files), skills = VALUES(skills), terms = VALUES(terms), cvs_checked = VALUES(cvs_checked),
            cvs_in_field = VALUES(cvs_in_field), message = VALUES(message), last_run_at = NOW()',
            [$code, $status, $f['nqr_files'], $f['skills'], $f['terms'], $f['cvs_checked'], $f['cvs_in_field'], $f['message']]);
    }

    // ---------------------------------------------------------------- using it

    /** @var array<string, list<array{skill:string, terms:list<string>}>>|null field => skills, once per request */
    private static ?array $cache = null;

    public static function forget(): void
    {
        self::$cache = null;
    }

    /** The field's skills with their wordings. */
    public function skills(string $code): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach ($this->app->db->all('SELECT function_code, skill, terms FROM field_skills ORDER BY id') as $r) {
                self::$cache[$r['function_code']][] = ['skill' => (string) $r['skill'], 'terms' => (array) json_decode((string) $r['terms'], true)];
            }
        }
        return self::$cache[$code] ?? [];
    }

    /**
     * Matching words for a requirement from its position's fields: every skill whose name, or one of whose wordings of
     * 5 letters or more, is in the requirement's text. [] when none matches (Claude then writes them). Pure given the
     * skills: tested directly through words().
     * @param list<array{skill:string, terms:list<string>}> $skills
     */
    public static function words(string $requirement, array $skills): array
    {
        $req = mb_strtolower($requirement);
        $out = [];
        foreach ($skills as $s) {
            $hit = false;
            foreach (array_merge([$s['skill']], $s['terms']) as $t) {
                $t = mb_strtolower(trim((string) $t));
                if (mb_strlen($t) >= 5 && preg_match(self::pattern($t), $req)) {
                    $hit = true;
                    break;
                }
            }
            if ($hit) {
                foreach (array_merge([mb_strtolower($s['skill'])], $s['terms']) as $t) {
                    $out[$t] = true;
                }
            }
        }
        return array_slice(RequirementTerms::clean(array_keys($out)), 0, RequirementTerms::MAX_TERMS);
    }

    /** For a position: the requirement's words from the inventory of each field the position is in. */
    public function wordsForRole(array $role, string $requirement): array
    {
        $skills = [];
        foreach ($this->roleFields($role) as $c) {
            $skills = array_merge($skills, $this->skills($c));
        }
        return $skills ? self::words($requirement, $skills) : [];
    }

    /** Wordings that are in more than one field's inventory: term => [field codes]. */
    public function inTwoFields(): array
    {
        $by = [];
        foreach ($this->app->db->all('SELECT function_code, terms FROM field_skills') as $r) {
            foreach ((array) json_decode((string) $r['terms'], true) as $t) {
                $by[$t][$r['function_code']] = true;
            }
        }
        return array_map('array_keys', array_filter($by, fn ($f) => count($f) > 1));
    }

    /** Takes a wording out of one field's inventory, for good (a rebuild keeps it out). */
    public function takeOut(string $code, string $term): bool
    {
        $db = $this->app->db;
        $term = mb_strtolower(trim($term));
        $changed = false;
        foreach ($db->all('SELECT id, terms, taken_out FROM field_skills WHERE function_code = ?', [$code]) as $i => $r) {
            $terms = (array) json_decode((string) $r['terms'], true);
            $new = array_values(array_filter($terms, fn ($t) => $t !== $term));
            $out = (array) json_decode((string) ($r['taken_out'] ?? '[]'), true);
            if ($new !== $terms || ($i === 0 && !in_array($term, $out, true))) {
                if ($i === 0 && !in_array($term, $out, true)) {
                    $out[] = $term;
                }
                $db->run('UPDATE field_skills SET terms = ?, taken_out = ?, updated_at = NOW() WHERE id = ?', [json_encode($new, JSON_UNESCAPED_UNICODE), $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : null, $r['id']]);
                $changed = $changed || $new !== $terms;
            }
        }
        self::$cache = null;
        if ($changed) {
            Audit::log('field_inventory_take_out', 'function', null, ['field' => $code, 'term' => $term]);
        }
        return $changed;
    }
}
