<?php
/**
 * The skills inventory for every field (update 095, 5 Dec 2026): reading the official register's pages (sectors,
 * qualification cards, the file link), keeping only wordings found in 3+ of our CVs or in the official file, a wording
 * under two skills kept once, words taken out staying out, a whole build with the official file downloaded and kept,
 * new positions taking their words from the inventory without Claude, and the nightly "due" rule. Claude and the
 * register are replaced by fakes: no cost, no network. LOCAL ONLY: throwaway field "ZZT"/"ZZU". Run: php tests/field-inventory-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\FieldInventory as FI;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\RequirementTerms;
use Eshcol\Ats\Services\Skills;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
(new Migrator($app))->run();
$db = $app->db;
// The local NQR catalogue (update 096) is a cache Recruit refills by itself. Emptied so every check below reads the
// fake register, not a real copy left on this PC.
$db->run('DELETE FROM nqr_catalogue');
$db->run('DELETE FROM nqr_sectors');
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};

echo "Reading the register\n";
$home = '<a href="https://www.nqr.gov.in/qualifications-search/6">BFSI </a><a href="https://www.nqr.gov.in/qualifications-search/29">Oﬃce Administration &amp; Facility Management </a>';
$check('sectors read with names', FI::parseSectors($home) === [6 => 'BFSI', 29 => 'Oﬃce Administration & Facility Management']);
// Live page, 5 Dec 2026: each sector is linked twice, by name in a list and again as a picture card with no text.
$live = "<li><a\n   href=\"https://www.nqr.gov.in/qualifications-search/2\">Aerospace &amp; Aviation</a>\n</li>"
    . "<div class=\"card\"><a href=\"https://www.nqr.gov.in/qualifications-search/2\">\n   <div class=\"card-body\"> <img alt=\"Aerospace &amp; Aviation\"><p>Aerospace &amp; Aviation</p></div></a></div>"
    . "<div class=\"card\"><a href=\"https://www.nqr.gov.in/qualifications-search/7\">\n <div class=\"card-body\"><p>Card only</p></div></a></div><li><a href=\"https://www.nqr.gov.in/qualifications-search/7\">Capital Goods</a></li>";
$check('next page: data-id before id (the live register)', FI::parseNextPage('</div><a href="#a" class="mt-1 more-result" data-id="12774" id="load_more_list">View More</a>') === '12774');
$check('next page: id before data-id', FI::parseNextPage('<a id="load_more_list" class="x" data-id="55">More</a>') === '55');
$check('last page: no link, no next page', FI::parseNextPage('<div class="card" data-id="9">x</div>') === null);
$check('the picture card does not blank the name (either order)', FI::parseSectors($live) === [2 => 'Aerospace & Aviation', 7 => 'Capital Goods']);
$cards = '<div class="card"> <a href="https://www.nqr.gov.in/qualifications/11243" target="_blank"> <figure></figure> <div class="card-body"> <h5 class="card-title">Accounts Assistant</h5> <span class="total-hrs"> 480 Hrs </span> <span class="total-hrs">Level 4</span> </div> </a> </div>'
    . '<div class="card"> <a href="https://www.nqr.gov.in/qualifications/12976" target="_blank"> <div class="card-body"> <h5 class="card-title">GST  Assistant</h5> <span class="total-hrs">Level 3.5</span></div></a></div>';
$check('qualification cards read with title and level', FI::parseCards($cards) === [11243 => ['title' => 'Accounts Assistant', 'level' => '4'], 12976 => ['title' => 'GST Assistant', 'level' => '3.5']]);
$check('the file link found on its page', FI::parsePdfLink('<a target="_blank" href="https://www.nqr.gov.in/qualification/file/BFSI_SSC_Accounts_Assistant_BSC_Q8103_Qfile_English.pdf"> <i></i>Qualification File </a>') === 'https://www.nqr.gov.in/qualification/file/BFSI_SSC_Accounts_Assistant_BSC_Q8103_Qfile_English.pdf');
$check('no link on another site', FI::parsePdfLink('<a href="https://evil.example/x.pdf">x</a>') === null);
$check('contents dot leaders tidied', FI::tidyText("Section 1 ........................ 3\nPrepare  GSTR-1") === "Section 1 \nPrepare GSTR-1");

echo "Only real wordings are kept\n";
$cvs = ['Filed GSTR-3B and GSTR 1 returns monthly. Prepared BRS.', 'GST return filing, GSTR3B, bank reconciliation statement', 'Monthly GST filing; GSTR-3B; Tally Prime', 'Tally ERP 9 and Tally Prime, bank reconcilation', 'Front office work', 'Tally Prime vouchers'];
$skills = [
    ['skill' => 'GST compliance', 'parts' => ['GSTR-3B', 'GSTR-9'], 'terms' => ['gstr-3b', 'gst filing', 'gst return filing', 'gstr-9', 'gst wizardry'], 'level_hint' => 'filed / assisted', 'from_official' => true],
    ['skill' => 'Bank reconciliation', 'parts' => [], 'terms' => ['bank reconciliation', 'brs', 'gstr-3b'], 'level_hint' => '', 'from_official' => false],
    ['skill' => 'Tally', 'parts' => ['Tally Prime'], 'terms' => ['tally prime', 'tally erp 9'], 'level_hint' => '', 'from_official' => false],
    ['skill' => 'Gst compliance', 'parts' => [], 'terms' => ['gst filing'], 'level_hint' => '', 'from_official' => false],
];
$v = FI::verify($skills, $cvs, 'The trainee will prepare GSTR-9 annual returns.', ['tally erp 9']);
$by = array_column($v, null, 'skill');
$check('found in 3+ CVs kept, with its count', in_array('gstr-3b', $by['GST compliance']['terms'] ?? [], true) && ($by['GST compliance']['hits']['gstr-3b'] ?? 0) === 3);
$check('in the official file kept though no CV has it', in_array('gstr-9', $by['GST compliance']['terms'] ?? [], true));
$check('Claude\'s invention dropped, with its count', ($by['GST compliance']['dropped']['gst wizardry'] ?? -1) === 0 && !in_array('gst wizardry', $by['GST compliance']['terms'], true));
$check('found in fewer than 3 CVs dropped, with its count', ($by['GST compliance']['dropped']['gst filing'] ?? -1) === 1);
$check('a wording under two skills stays with the first', !in_array('gstr-3b', $by['Bank reconciliation']['terms'] ?? [], true));
$check('a word you took out stays out', !in_array('tally erp 9', $by['Tally']['terms'] ?? [], true) && !isset($by['Tally']['dropped']['tally erp 9']));
$check('the same skill twice is kept once', count(array_filter($v, fn ($s) => $s['key'] === 'gst compliance')) === 1);
$check('sources say official file, our CVs and Claude', ($by['GST compliance']['sources'] ?? '') === 'nqr,cv,ai' && ($by['Tally']['sources'] ?? '') === 'cv,ai');

echo "Words for a requirement\n";
$inv = [['skill' => 'GST compliance', 'terms' => ['gstr-3b', 'gstr-1', 'gst return filing']], ['skill' => 'Tally', 'terms' => ['tally prime', 'tally']]];
$w = FI::words('GST returns (GSTR-1 and GSTR-3B)', $inv);
$check('a requirement naming a part gets the skill\'s words', in_array('gst return filing', $w, true) && in_array('gst compliance', $w, true) && !in_array('tally prime', $w, true));
$check('two skills in one requirement get both', in_array('tally prime', FI::words('Tally Prime and GSTR-3B filing', $inv), true));
$check('a short word alone does not match ("tally" < 5 letters needs the name)', FI::words('Good communication skills', $inv) === []);

echo "A whole build\n";
foreach (['ZZT', 'ZZU'] as $c) {
    $db->run('DELETE FROM field_skills WHERE function_code = ?', [$c]);
    $db->run('DELETE FROM field_inventory_runs WHERE function_code = ?', [$c]);
    $db->run('INSERT IGNORE INTO functions (code, name, sort, hint) VALUES (?, ?, 999, ?)', [$c, "Zz Field $c", 'test field']);
}
$db->run("DELETE FROM nqr_files WHERE nqr_id IN (990001, 990002)");
foreach ($db->all("SELECT id FROM candidates WHERE full_name LIKE 'Zz Inv %'") as $old) {
    $db->run('DELETE FROM candidates WHERE id = ?', [$old['id']]);
}
foreach ($db->all("SELECT id FROM clients WHERE name LIKE 'Zz Inventory %'") as $old) {
    $db->run('DELETE FROM roles WHERE client_id = ?', [$old['id']]);
    $db->run('DELETE FROM clients WHERE id = ?', [$old['id']]);
}
$tag = substr(md5((string) microtime(true)), 0, 6);
$client = $db->insert('clients', ['name' => "Zz Inventory $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Accounts Executive $tag", 'status' => 'open', 'function_codes' => 'ZZT', 'score_threshold' => 0, 'accepts_routed' => 0]);
$cands = [];
$texts = array_merge(array_fill(0, 8, 'Accounts executive. Filed GSTR-3B and GSTR-1 every month, GST return filing for clients, Tally Prime entries, ledger scrutiny and petty cash. ' . str_repeat('Worked with the finance team on month end closing. ', 5)),
    array_fill(0, 4, 'Accountant. Bank reconciliation statement, BRS every month, accounts payable, vendor payments. ' . str_repeat('Handled audits and statutory payments for the group companies. ', 5)));
foreach ($texts as $i => $text) {
    $cid = $db->insert('candidates', ['full_name' => "Zz Inv $i $tag", 'phone' => '97000' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'phone_norm' => '97000' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'source' => 'manual']);
    $cands[] = $cid;
    $db->insert('cv_files', ['candidate_id' => $cid, 'sha256' => hash('sha256', "inv$i-$tag"), 'original_name' => "cv$i.txt", 'ext' => 'txt', 'storage_path' => 'x', 'size_bytes' => 1, 'text_status' => 'ok', 'text' => $text]);
    $db->insert('candidate_categories', ['candidate_id' => $cid, 'function_code' => 'ZZT', 'source' => 'free', 'is_current' => 1]);
}
$fi = new FI($app);
$check('a field with an open position and no inventory is due tonight', isset($fi->due()['ZZT']));
$dom = new \Dompdf\Dompdf();
$dom->loadHtml('<p>QUALIFICATION FILE Zz Accounts Assistant. The trainee will prepare GSTR-9 annual returns and e-way bills.</p>');
$dom->render();
$pdf = (string) $dom->output();
$calls = [];
$fi->http = function (string $url, ?array $post) use ($pdf, &$calls) {
    $calls[] = $url;
    return match (true) {
        $url === FI::NQR . '/' => '<a href="https://www.nqr.gov.in/qualifications-search/6">BFSI </a>',
        str_ends_with($url, '/qualifications-search/6') => '<input type="hidden" name="_token" value="tok123"><input type="hidden" name="qualificationids" class="qualificationids" value="990001,990002">',
        str_ends_with($url, '/filter-search/loadmore') => ($post['_token'] ?? '') === 'tok123' && ($post['qualificationidsArrayIds'] ?? '') === '990001,990002'
            ? '<a href="https://www.nqr.gov.in/qualifications/990001" target="_blank"><h5 class="card-title">Zz Accounts Assistant</h5><span>Level 4</span></a><a href="https://www.nqr.gov.in/qualifications/990002"><h5>Zz Bank Teller</h5><span>Level 3</span></a>' : 'No Data',
        str_ends_with($url, '/qualifications/990001') => '<a href="https://www.nqr.gov.in/qualification/file/Zz_Accounts_Assistant_Qfile.pdf">Qualification File</a>',
        str_ends_with($url, 'Zz_Accounts_Assistant_Qfile.pdf') => $pdf,
        default => throw new \RuntimeException("unexpected $url"),
    };
};
$asked = [];
$fi->asker = function (string $purpose, string $user) use (&$asked) {
    $asked[$purpose] = $user;
    return match ($purpose) {
        'nqr_sectors' => ['ids' => [6, 77777]],
        'nqr_qualifications' => ['ids' => [990001]],
        'field_inventory' => ['skills' => [
            ['skill' => 'GST compliance', 'parts' => ['GSTR-3B', 'GSTR-1', 'GSTR-9', 'e-way bill'], 'terms' => ['gst return filing', 'gst wizardry'], 'level_hint' => 'filed / prepared', 'from_official' => true],
            ['skill' => 'Bank reconciliation', 'parts' => [], 'terms' => ['bank reconciliation statement', 'brs'], 'level_hint' => '', 'from_official' => false],
            ['skill' => 'Tally', 'parts' => ['Tally Prime'], 'terms' => ['tally prime'], 'level_hint' => '', 'from_official' => false],
            ['skill' => 'SAP FICO', 'parts' => [], 'terms' => ['sap fico'], 'level_hint' => '', 'from_official' => false],
        ]],
    };
};
$line = $fi->runDue(5);
$check('built tonight with a line for Scheduled jobs', str_contains($line, 'Zz Field ZZT: 3 skills'));
$nf = $db->one('SELECT * FROM nqr_files WHERE nqr_id = 990001');
$check('the official file is downloaded, kept and read', $nf && $nf['status'] === 'fetched' && is_file($app->storage((string) $nf['file_path'])) && str_contains((string) $nf['pages_text'], 'GSTR-9')
    && $nf['function_codes'] === 'ZZT' && $nf['level'] === '4' && $nf['sector'] === 'BFSI');
$check('only the qualification Claude picked is downloaded', !$db->col('SELECT 1 FROM nqr_files WHERE nqr_id = 990002'));
$check('Claude was given the official text and our CVs', str_contains($asked['field_inventory'] ?? '', 'prepare GSTR-9') && str_contains($asked['field_inventory'] ?? '', 'Filed GSTR-3B'));
$check('Claude picked sectors from the real list only (77777 ignored)', count(array_filter($calls, fn ($u) => str_contains($u, 'qualifications-search/'))) === 1);
$rows = array_column($db->all("SELECT * FROM field_skills WHERE function_code = 'ZZT'"), null, 'skill');
$gst = (array) json_decode((string) ($rows['GST compliance']['terms'] ?? '[]'), true);
$check('kept: in 3+ CVs or the official file; dropped: invented', in_array('gstr-3b', $gst, true) && in_array('gstr-9', $gst, true) && in_array('e-way bill', $gst, true) && !in_array('gst wizardry', $gst, true));
$check('a skill no CV or file has is left out (SAP FICO)', !isset($rows['SAP FICO']));
$run = $db->one("SELECT * FROM field_inventory_runs WHERE function_code = 'ZZT'");
$check('run recorded: done, 3 skills, 1 file, 12 CVs checked', $run && $run['status'] === 'done' && (int) $run['skills'] === 3 && (int) $run['nqr_files'] === 1 && (int) $run['cvs_checked'] === 12);
$check('not due again until 100 more CVs', !isset($fi->due()['ZZT']));
$calls = [];
$fi->build('ZZT');
$check('a rebuild uses the kept file, no download again', !array_filter($calls, fn ($u) => str_ends_with($u, '.pdf')));
// Live, 5 Dec 2026: Claude's pick of sectors was cut short, so a field was built with 0 official files. It is tried again the next night.
$keep = $db->one("SELECT nqr_files, message, last_run_at FROM field_inventory_runs WHERE function_code = 'ZZT'");
$db->run("UPDATE field_inventory_runs SET nqr_files = 0, message = '0 official file(s). Official files: The answer was cut short.', last_run_at = ? WHERE function_code = 'ZZT'", [date('Y-m-d H:i:s', time() - 21 * 3600)]);
$check('official files failed last night: built again tonight', isset($fi->due()['ZZT']));
$db->run("UPDATE field_inventory_runs SET last_run_at = NOW() WHERE function_code = 'ZZT'");
$check('but not again within the same night', !isset($fi->due()['ZZT']));
$db->run("UPDATE field_inventory_runs SET nqr_files = 0, message = '0 official file(s).', last_run_at = ? WHERE function_code = 'ZZT'", [date('Y-m-d H:i:s', time() - 21 * 3600)]);
$check('no official file fits (no error): not built again', !isset($fi->due()['ZZT']));
$db->run("UPDATE field_inventory_runs SET nqr_files = ?, message = ?, last_run_at = ? WHERE function_code = 'ZZT'", [$keep['nqr_files'], $keep['message'], $keep['last_run_at']]);

echo "New positions take their words from the inventory\n";
FI::forget();
$req = "Zz GSTR-1 and GSTR-3B returns $tag";
$db->insert('role_criteria', ['role_id' => $role, 'kind' => 'must', 'value' => $req]);
$rt = new RequirementTerms($app);
$n = $rt->generate($role, false);
$saved = $db->one('SELECT * FROM requirement_terms WHERE phrase_key = ?', [Skills::phraseKey($req)]);
$check('written from the inventory, no Claude call', $n === 1 && $saved && $saved['source'] === 'inventory' && in_array('gst return filing', (array) json_decode((string) $saved['terms'], true), true));

echo "A position with no field set\n";
$role2 = $db->insert('roles', ['client_id' => $client, 'title' => "Zz No Field $tag", 'status' => 'open', 'score_threshold' => 0, 'accepts_routed' => 0]);
$stage = (int) $db->col('SELECT id FROM stages ORDER BY sort LIMIT 1');
foreach ($cands as $cid) {
    $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $role2, 'stage_id' => $stage, 'source' => 'upload']);
}
$check('takes the field most of its applicants are in', $fi->roleFields($db->one('SELECT * FROM roles WHERE id = ?', [$role2])) === ['ZZT']);
$check('a field set on the position wins', $fi->roleFields(['id' => $role2, 'function_codes' => 'ZZU, ZZT']) === ['ZZU', 'ZZT']);
$check('too few applicants: no field', $fi->roleFields(['id' => $role]) === []);
$db->run('DELETE FROM applications WHERE role_id = ?', [$role2]);
$db->run('DELETE FROM roles WHERE id = ?', [$role2]);

echo "Words in two fields\n";
$db->insert('field_skills', ['function_code' => 'ZZU', 'skill_key' => 'water quality', 'skill' => 'Water quality', 'terms' => json_encode(['tally prime', 'tds meter'])]);
FI::forget();
$two = $fi->inTwoFields();
$check('a word in two fields is listed with both', isset($two['tally prime']) && count($two['tally prime']) === 2);
$check('taken out of one field', $fi->takeOut('ZZU', 'tally prime') && !isset($fi->inTwoFields()['tally prime']));
$fi->takeOut('ZZT', 'brs');
$fi->build('ZZT');
$all = array_merge(...array_map(fn ($r) => (array) json_decode((string) $r['terms'], true), $db->all("SELECT terms FROM field_skills WHERE function_code = 'ZZT'")));
$check('a rebuild keeps it out', !in_array('brs', $all, true) && in_array('bank reconciliation statement', $all, true));

echo "The local catalogue\n";
// The catalogue is a cache Recruit refills by itself: emptied here so the test starts from nothing (LOCAL ONLY).
$db->run('DELETE FROM nqr_catalogue');
$db->run('DELETE FROM nqr_sectors');
$fi = new FI($app);
$check('an empty catalogue is due and not ready', $fi->catalogueDue() && !$fi->catalogueReady());
$sectorPages = [6 => '990001,990002', 8 => '990003,990005'];
$cardsFor = [
    6 => '<a href="https://www.nqr.gov.in/qualifications/990001"><h5>Zz Accounts Assistant</h5><span>Level 4</span></a><a href="https://www.nqr.gov.in/qualifications/990002"><h5>Zz Bank Teller</h5><span>Level 3</span></a>',
    // Two pages, the "View More" link written as on the live register (data-id before id).
    8 => '<a href="https://www.nqr.gov.in/qualifications/990003"><h5>Zz CNC Operator</h5><span>Level 4</span></a><a href="#a" class="more-result" data-id="990003" id="load_more_list">View More</a>',
    '8p2' => '<a href="https://www.nqr.gov.in/qualifications/990005"><h5>Zz Lathe Operator</h5><span>Level 3</span></a>',
];
$calls = [];
$fi->http = function (string $url, ?array $post) use (&$calls, &$sectorPages, &$cardsFor) {
    $calls[] = $url;
    if ($url === FI::NQR . '/') {
        return '<a href="https://www.nqr.gov.in/qualifications-search/6">BFSI</a><a href="https://www.nqr.gov.in/qualifications-search/8">Capital Goods</a>'
            . '<a href="https://www.nqr.gov.in/qualifications-search/6">\n<div></div></a>';
    }
    if (preg_match('#/qualifications-search/(\d+)$#', $url, $m)) {
        return '<input type="hidden" name="_token" value="tok"><input type="hidden" name="qualificationids" value="' . $sectorPages[(int) $m[1]] . '">';
    }
    if (str_ends_with($url, '/filter-search/loadmore')) {
        foreach ($sectorPages as $sid => $ids) {
            if ($post['qualificationidsArrayIds'] === $ids) {
                return $post['id'] !== '' ? $cardsFor[$sid . 'p2'] : $cardsFor[$sid];
            }
        }
    }
    if (str_ends_with($url, '/qualifications/990001')) {
        return '<a href="https://www.nqr.gov.in/qualification/file/Zz_Accounts_Assistant_Qfile.pdf">File</a>';
    }
    if (str_ends_with($url, 'Zz_Accounts_Assistant_Qfile.pdf')) {
        return $GLOBALS['pdf'];
    }
    throw new \RuntimeException("unexpected $url");
};
$GLOBALS['pdf'] = $pdf;
$line = $fi->refreshCatalogue(60);
$check('sectors listed and read in one go', str_contains($line, '2 sectors listed') && str_contains($line, '2 sector(s) read, 4 qualifications') && str_contains($line, 'up to date'));
$sum = $fi->catalogueSummary();
$check('summary: 2 sectors, 4 qualifications (page 2 read too)', $sum['sectors'] === 2 && $sum['read'] === 2 && $sum['qualifications'] === 4);
$check('ready, and not due again for a month', $fi->catalogueReady() && !$fi->catalogueDue());
$found = $fi->searchCatalogue('zz cnc');
$check('search by words in the title', count($found) === 1 && $found[0]['title'] === 'Zz CNC Operator' && $found[0]['sector'] === 'Capital Goods' && $found[0]['level'] === '4');
$check('search: a word not in any title finds nothing', $fi->searchCatalogue('zz welding') === []);
$check('search: % is a letter, not a wildcard', $fi->searchCatalogue('%%') === []);
// A field build now picks from the local copy: no home page, no sector pages, no list from the register.
$db->run('DELETE FROM nqr_files WHERE nqr_id IN (990001, 990002, 990003)');
$calls = [];
$asked = [];
$fi->asker = function (string $purpose, string $user) use (&$asked) {
    $asked[$purpose] = $user;
    return $purpose === 'nqr_sectors' ? ['ids' => [6]] : ['ids' => [990001]];
};
$files = $fi->officialFiles('ZZT', 'Zz Field ZZT', ['Zz Accounts']);
$check('picked from the local catalogue: only the file is downloaded', count($files) === 1 && !array_filter($calls, fn ($u) => $u === FI::NQR . '/' || str_contains($u, 'qualifications-search') || str_contains($u, 'loadmore')));
$check('Claude is shown sectors by name', str_contains($asked['nqr_sectors'] ?? '', '6: BFSI') && str_contains($asked['nqr_sectors'] ?? '', '8: Capital Goods'));
$check('and the qualifications of the sector it picked', str_contains($asked['nqr_qualifications'] ?? '', '990001: Zz Accounts Assistant, level 4, BFSI') && !str_contains($asked['nqr_qualifications'] ?? '', 'CNC'));
// A month later: a qualification gone from the register goes from the copy; a new one comes in.
$db->run('UPDATE nqr_sectors SET refreshed_at = NOW() - INTERVAL 31 DAY, listed_at = NOW() - INTERVAL 31 DAY');
$db->run('UPDATE nqr_catalogue SET seen_at = NOW() - INTERVAL 31 DAY');
$sectorPages[6] = '990001,990004';
$cardsFor[6] = '<a href="https://www.nqr.gov.in/qualifications/990001"><h5>Zz Accounts Assistant</h5><span>Level 4</span></a><a href="https://www.nqr.gov.in/qualifications/990004"><h5>Zz GST Assistant</h5><span>Level 3.5</span></a>';
$check('a month later it is due again', $fi->catalogueDue());
$fi->refreshCatalogue(60);
$ids = array_map('intval', array_column($db->all('SELECT nqr_id FROM nqr_catalogue WHERE sector_id = 6 ORDER BY nqr_id'), 'nqr_id'));
$check('the monthly read drops the gone one and adds the new one', $ids === [990001, 990004]);
// The register not answering: what we have is kept, and the sector is tried again next run.
$db->run('UPDATE nqr_sectors SET refreshed_at = NOW() - INTERVAL 31 DAY WHERE id = 8');
$fi->http = function (string $url) {
    if (str_contains($url, 'qualifications-search/8')) {
        throw new \RuntimeException('The official register did not answer (0).');
    }
    throw new \RuntimeException("unexpected $url");
};
$line = $fi->refreshCatalogue(60);
$check('register down: said so, copy kept, still due', str_contains($line, 'did not answer') && (int) $db->col('SELECT COUNT(*) FROM nqr_catalogue WHERE sector_id = 8') === 2 && $fi->catalogueDue());
$db->run('DELETE FROM nqr_catalogue');
$db->run('DELETE FROM nqr_sectors');
@unlink($app->storage('nqr/nqr-990001.pdf'));

// tidy up
@unlink($app->storage('nqr/nqr-990001.pdf'));
$db->run('DELETE FROM nqr_files WHERE nqr_id IN (990001, 990002)');
$db->run('DELETE FROM requirement_terms WHERE phrase_key = ?', [Skills::phraseKey($req)]);
$db->run('DELETE FROM role_criteria WHERE role_id = ?', [$role]);
$db->run('DELETE FROM settings WHERE k = ?', ["req_cov_$role"]);
foreach ($cands as $cid) {
    $db->run('DELETE FROM candidates WHERE id = ?', [$cid]);
}
$db->run('DELETE FROM roles WHERE id = ?', [$role]);
$db->run('DELETE FROM clients WHERE id = ?', [$client]);
foreach (['ZZT', 'ZZU'] as $c) {
    $db->run('DELETE FROM field_skills WHERE function_code = ?', [$c]);
    $db->run('DELETE FROM field_inventory_runs WHERE function_code = ?', [$c]);
    $db->run('DELETE FROM candidate_categories WHERE function_code = ?', [$c]);
    $db->run('DELETE FROM functions WHERE code = ?', [$c]);
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
