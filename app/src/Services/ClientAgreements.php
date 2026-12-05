<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * The client agreement (Benjamin, 5 Dec 2026: "incorporate it into Recruit so we can send it from Recruit").
 * The Recruitment Service Agreement v2 (Oct 2026), word for word, with only the blanks filled from the client's
 * record: name, registered address, GSTIN, the signatory, and the Schedule (fee, payment days, guarantee, replacement
 * timeline, fee protection). His decisions: Eshcol signs as Managing Director; accepting online is fine; the date is
 * the day the client accepts; clause 3.4 gives the higher of 18% and the MSMED Act rate.
 *
 * Sending freezes a copy (body and terms), so a later change to the client's fee never rewrites it. The client opens
 * a personal link, types their name and designation, ticks "authorised" and accepts; who, when, IP and a fingerprint
 * of the exact text are kept, and both sides get the accepted PDF. A client who prefers paper signs the PDF and you
 * upload the signed copy. Recruit never reminds the client by itself: My day shows one line after 7 days.
 */
final class ClientAgreements
{
    public const VERSION = 'v2 (Oct 2026)';
    public const TITLE = 'Recruitment Service Agreement';
    public const DATE_MARK = '{{AGREEMENT_DATE}}';
    public const DEFAULT_TIMELINE = '4 to 12 weeks, depending on the level of the role';
    public const DEFAULT_PROTECTION_MONTHS = 12;
    /** Days after sending before My day shows "not yet accepted". */
    public const NUDGE_DAYS = 7;
    public const STATUS = ['sent' => 'Sent, waiting for the client', 'accepted' => 'Accepted online', 'signed' => 'Signed copy uploaded', 'replaced' => 'Replaced by a newer one'];

    /** Eshcol's side, as in the agreement. */
    public const AGENCY = [
        'name' => 'Eshcol Global Services Private Limited',
        'cin' => 'U74999TN2017PTC117639',
        'gstin' => '33AAECE7199R1ZS',
        'udyam' => 'UDYAM-TN-02-0015575',
        'address' => '#714A, Cabin # 3, Spencer Plaza, 7th Floor, Phase-II, #769, Anna Salai, Thousand Lights, Chennai – 600 002',
        'signatory' => 'Benjamin Basker',
        'designation' => 'Managing Director',
        'email' => 'benjamin@eshcolglobal.com',
    ];

    public function __construct(private readonly App $app)
    {
    }

    // ---------------------------------------------------------------- filling it in

    /** What is still missing before it can go, in plain words. Empty = ready. Pure: tested directly. */
    public static function missing(array $client, ?array $contact): array
    {
        $out = [];
        if (trim((string) ($client['legal_name'] ?? '')) === '') {
            $out[] = 'the client\'s legal name';
        }
        if (trim((string) ($client['billing_address'] ?? '')) === '') {
            $out[] = 'the registered (billing) address';
        }
        if (trim((string) ($client['gstin'] ?? '')) === '') {
            $out[] = 'the GSTIN';
        }
        if (!in_array($client['fee_type'] ?? null, ['percent', 'fixed'], true) || (float) ($client['fee_value'] ?? 0) <= 0) {
            $out[] = 'the fee';
        }
        if (($client['payment_terms_days'] ?? null) === null || $client['payment_terms_days'] === '') {
            $out[] = 'the payment terms (days)';
        }
        if (empty($client['replacement_days'])) {
            $out[] = 'the replacement guarantee (days)';
        }
        if (!$contact) {
            $out[] = 'a contact to sign it';
        } elseif (!filter_var((string) ($contact['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            $out[] = 'an email address for ' . $contact['name'];
        }
        return $out;
    }

    private static function pct(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    /** The Schedule's lines, from the client's record. Pure: tested directly. */
    public static function terms(array $client): array
    {
        $fixed = ($client['fee_type'] ?? '') === 'fixed';
        $v = (float) ($client['fee_value'] ?? 0);
        $fee = $fixed
            ? '₹' . number_format($v, 0, '.', ',') . ' per Candidate Engaged, plus GST'
            : self::pct($v) . '% of the Candidate\'s Annual Remuneration' . (abs($v - 8.33) < 0.005 ? ' (equivalent to one month\'s remuneration)' : '') . ', plus GST';
        $days = (int) ($client['payment_terms_days'] ?? 0);
        $months = (int) ($client['fee_protection_months'] ?? 0) ?: self::DEFAULT_PROTECTION_MONTHS;
        return [
            'fixed' => $fixed,
            'fee' => $fee,
            'payment_days' => $days,
            'payment' => 'Within ' . $days . ' day' . ($days === 1 ? '' : 's') . ' of the invoice date',
            'guarantee' => (int) ($client['replacement_days'] ?? 0) . ' days from the Candidate\'s date of joining',
            'timeline' => trim((string) ($client['replacement_timeline'] ?? '')) ?: self::DEFAULT_TIMELINE,
            'protection' => $months . ' month' . ($months === 1 ? '' : 's') . ' from the date of Introduction',
        ];
    }

    /**
     * The agreement as HTML, word for word from v2 with the blanks filled. The date stays as DATE_MARK until the
     * client accepts (see withDate). Pure: tested directly.
     * @param array $sig signatory: name, designation, email
     */
    public static function body(array $client, array $sig, array $t): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $a = self::AGENCY;
        $cname = trim((string) ($client['legal_name'] ?? '')) ?: (string) $client['name'];
        $addr = trim((string) preg_replace('/\s*\n\s*/', ', ', trim((string) ($client['billing_address'] ?? ''))));
        $fee31 = $t['fixed']
            ? 'For each Candidate Engaged, the Client will pay the Agency the fee set out in the Schedule (the "Fee").'
            : 'For each Candidate Engaged, the Client will pay the Agency a fee (the "Fee") at the rate set out in the Schedule, calculated on the Candidate\'s Annual Remuneration.';
        $sections = [
            ['1.', 'Definitions', [
                '1.1' => '"Candidate" means a person introduced by the Agency to the Client.',
                '1.2' => '"Introduction" means the Agency sending the Client a CV or any other information that identifies a Candidate. The date of Introduction is the date that information is first sent.',
                '1.3' => '"Engagement" means the employment or engagement of a Candidate in any capacity (permanent, fixed-term, contract, consultancy or through another agency) by the Client, its group companies, or any third party to whom the Client passes the Candidate\'s details. "Engaged" has the same meaning.',
                '1.4' => '"Annual Remuneration" means the Candidate\'s gross annual cost-to-company for the first 12 months of the Engagement, including fixed pay, allowances, employer retirement contributions, joining bonus and target variable pay.',
            ]],
            ['2.', 'Services and term', [
                '2.1' => 'The Agency will source, screen and present Candidates who match the positions and requirements specified by the Client, and will carry out reference checks when the Client asks.',
                '2.2' => 'The Agency will take reasonable care in screening Candidates but does not guarantee the accuracy of information given by Candidates or referees. The Client is responsible for its final selection, for verifying qualifications, background and statutory requirements, and for the terms of employment it offers.',
                '2.3' => 'The Client will share a job description and salary range for each position, give feedback on Candidates within five working days, and promptly inform the Agency of any offer made to or accepted by a Candidate, with the agreed Annual Remuneration.',
                '2.4' => 'This Agreement starts on the date above and continues until either party ends it by giving 30 days\' written notice. Fees for Candidates introduced before termination remain payable, and clauses 3, 4, 6 and 8 survive termination.',
            ]],
            ['3.', 'Fees and payment', [
                '3.1' => $fee31,
                '3.2' => 'The Agency will invoice the Fee on the Candidate\'s date of joining. The Client will pay within ' . $t['payment_days'] . ' day' . ($t['payment_days'] === 1 ? '' : 's') . ' of the invoice date, by bank transfer to the account stated on the invoice.',
                '3.3' => 'GST and any other applicable taxes are payable in addition to the Fee. Where the Client deducts tax at source, it will provide the TDS certificate within the statutory time.',
                '3.4' => 'Overdue amounts carry interest from the due date until payment at 18% per annum or, if higher, the rate payable under section 16 of the Micro, Small and Medium Enterprises Development Act, 2006 (compound interest with monthly rests at three times the bank rate notified by the Reserve Bank of India). The Agency is registered under Udyam (' . $a['udyam'] . '), and the delayed-payment provisions of that Act apply.',
                '3.5' => 'The Client will reimburse, at actual cost, any expenses it approves in advance in writing, such as advertising, job fairs, or Candidate travel and stay.',
            ]],
            ['4.', 'Fee protection', [
                '4.1' => 'A Fee is payable if the Client Engages a Candidate within the fee protection period in the Schedule, counted from the date of Introduction. This applies to any position, and whether the Candidate applies directly or through another source.',
                '4.2' => 'Candidate details are confidential to the Client. If the Client passes them to a third party who Engages the Candidate within the fee protection period, the Client will pay the Fee, and no replacement or credit applies.',
                '4.3' => 'If the Client Engages any member of the Agency\'s staff with whom it has dealt, while that person is employed by the Agency or within six months of their leaving, the Client will pay a Fee as if that person were a Candidate.',
            ]],
            ['5.', 'Replacement guarantee', [
                '5.1' => 'If a Candidate resigns or stops working for the Client within the guarantee period in the Schedule, counted from the date of joining, the Agency will provide one replacement Candidate for the same position at no additional Fee.',
                '5.2' => 'The guarantee applies only if (a) the Fee was paid by its due date; (b) the Client notifies the Agency in writing within seven days of the Candidate leaving; and (c) the position, its responsibilities and remuneration are unchanged. It does not apply where the Candidate leaves because of redundancy, restructuring, or a change made by the Client to the terms of employment.',
                '5.3' => 'The Agency will present replacement Candidates within the timeline in the Schedule. If it cannot, it will issue a credit note for the Fee (excluding taxes already paid), which the Client may use against any Fee payable within the next 12 months.',
                '5.4' => 'If the Client re-engages the same Candidate within 12 months of their leaving, the replacement or credit note is cancelled and the original Fee is payable.',
            ]],
            ['6.', 'Confidentiality and data protection', [
                '6.1' => 'Each party will keep confidential all information it receives from the other under this Agreement and will use it only for the purposes of this Agreement.',
                '6.2' => 'Candidate information is shared only for the Client\'s recruitment. The Client will handle it in line with the Digital Personal Data Protection Act, 2023, will not contact a Candidate\'s current employer or referees without the Candidate\'s consent, and will delete the details of Candidates it does not Engage once they are no longer needed.',
            ]],
            ['7.', 'Non-solicitation', [
                '7.1' => 'While this Agreement is in force, the Agency will not approach the Client\'s employees about other opportunities. This does not apply where an employee approaches the Agency on their own initiative or responds to a public advertisement.',
            ]],
            ['8.', 'Liability', [
                '8.1' => 'The Agency will provide its services with reasonable skill and care. It is not liable for any indirect or consequential loss, or for any loss arising from a Candidate\'s acts or omissions after Engagement. The Agency\'s total liability under this Agreement is limited to the Fee received for the Candidate concerned.',
            ]],
            ['9.', 'General', [
                '9.1' => 'This Agreement, including its Schedule, is the entire agreement between the parties on its subject and prevails over any other terms put forward by the Client. It may be changed only in writing signed by both parties.',
                '9.2' => 'Notices may be sent by email: to the Agency at ' . $a['email'] . ', and to the Client at the email address given below its signature.',
                '9.3' => 'Neither party is liable for any delay caused by events beyond its reasonable control.',
                '9.4' => 'If any provision is found to be unenforceable, the rest of this Agreement remains in force.',
                '9.5' => 'Each signatory confirms that they are authorised to sign on behalf of their party.',
                '9.6' => 'This Agreement is governed by the laws of India, and the courts at Chennai have exclusive jurisdiction.',
            ]],
        ];
        $h = '<div class="agr">'
            . '<h1 class="agr-title">' . strtoupper(self::TITLE) . '</h1>'
            . '<p>This Agreement is made at Chennai on <b>' . self::DATE_MARK . '</b> between:</p>'
            . '<p><b>' . $e($a['name']) . '</b> (CIN ' . $a['cin'] . ', GSTIN ' . $a['gstin'] . '), a company incorporated under the Companies Act, 2013, having its registered office at ' . $e($a['address']) . ' (the "Agency"); and</p>'
            . '<p><b>' . $e($cname) . '</b>, a company having its registered office at ' . $e($addr) . ', GSTIN ' . $e(strtoupper(trim((string) $client['gstin']))) . ' (the "Client").</p>'
            . '<p>The Agency and the Client agree as follows:</p>';
        foreach ($sections as [$n, $head, $clauses]) {
            $h .= '<h2>' . $n . ' ' . $e($head) . '</h2>';
            foreach ($clauses as $k => $txt) {
                $h .= '<p class="cl"><span class="n">' . $k . '</span> ' . $e($txt) . '</p>';
            }
        }
        $sigBlock = fn (string $for, string $name, string $desig, string $email) => '<td><p class="for">For ' . $e($for) . '</p><p class="line">&nbsp;</p>'
            . '<p>Name: ' . $e($name) . '</p><p>Designation: ' . $e($desig) . '</p><p>Email: ' . $e($email) . '</p><p>Date: ' . self::DATE_MARK . '</p></td>';
        $h .= '<p style="margin-top:16px">Signed by the authorised representatives of the parties on the date first written above.</p>'
            . '<table class="sigs"><tr>' . $sigBlock($a['name'], $a['signatory'], $a['designation'], $a['email'])
            . $sigBlock($cname, (string) ($sig['name'] ?? ''), (string) ($sig['designation'] ?? ''), (string) ($sig['email'] ?? '')) . '</tr></table>'
            . '<h2 class="sched">SCHEDULE – COMMERCIAL TERMS</h2><table class="schedule">'
            . '<tr><td class="k">Fee</td><td>' . $e($t['fee']) . '</td></tr>'
            . '<tr><td class="k">Payment terms</td><td>' . $e($t['payment']) . '</td></tr>'
            . '<tr><td class="k">Guarantee period</td><td>' . $e($t['guarantee']) . '</td></tr>'
            . '<tr><td class="k">Replacement timeline</td><td>' . $e($t['timeline']) . '</td></tr>'
            . '<tr><td class="k">Fee protection period</td><td>' . $e($t['protection']) . '</td></tr>'
            . '</table></div>';
        return $h;
    }

    /** The body with its date: the day accepted, or words saying it is the day of acceptance. Pure: tested directly. */
    public static function withDate(string $body, ?string $date): string
    {
        return str_replace(self::DATE_MARK, $date !== null ? date('j F Y', strtotime($date)) : 'the date the Client accepts it', $body);
    }

    /** The fingerprint of the exact text accepted. */
    public static function fingerprint(string $html): string
    {
        return hash('sha256', $html);
    }

    // ---------------------------------------------------------------- records

    public function client(int $clientId): ?array
    {
        return $this->app->db->one('SELECT * FROM clients WHERE id = ?', [$clientId]);
    }

    public function contact(int $clientId, int $contactId): ?array
    {
        return $this->app->db->one('SELECT * FROM client_contacts WHERE id = ? AND client_id = ?', [$contactId, $clientId]);
    }

    /** Every agreement for a client, newest first. */
    public function forClient(int $clientId): array
    {
        return $this->app->db->all('SELECT a.*, u.name AS sent_by_name FROM client_agreements a LEFT JOIN users u ON u.id = a.sent_by WHERE a.client_id = ? ORDER BY a.id DESC', [$clientId]);
    }

    /** The one in force: accepted or signed, newest. */
    public function current(int $clientId): ?array
    {
        return $this->app->db->one("SELECT * FROM client_agreements WHERE client_id = ? AND status IN ('accepted','signed') ORDER BY id DESC LIMIT 1", [$clientId]);
    }

    public function byToken(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{20,64}$/', $token)) {
            return null;
        }
        $a = $this->app->db->one('SELECT a.*, c.name AS client, c.legal_name FROM client_agreements a JOIN clients c ON c.id = a.client_id WHERE a.token_hash = ?', [hash('sha256', $token)]);
        return $a ?: null;
    }

    /** The preview, as the client would get it now. */
    public function preview(int $clientId, ?int $contactId): array
    {
        $client = $this->client($clientId);
        $contact = $contactId ? $this->contact($clientId, $contactId) : null;
        $missing = $client ? self::missing($client, $contact) : ['the client'];
        $sig = ['name' => $contact['name'] ?? '', 'designation' => $contact['designation'] ?? '', 'email' => $contact['email'] ?? ''];
        return ['client' => $client, 'contact' => $contact, 'missing' => $missing, 'terms' => $client ? self::terms($client) : [],
            'body' => $client ? self::body($client, $sig, self::terms($client)) : ''];
    }

    /**
     * Sends it: freezes a copy, replaces any earlier one still waiting, emails the signatory the PDF and their link.
     * @return int|string the agreement's id, or what is missing
     */
    public function send(int $clientId, int $contactId, int $userId, string $note = ''): int|string
    {
        $p = $this->preview($clientId, $contactId);
        if ($p['missing']) {
            return 'Still missing: ' . implode(', ', $p['missing']) . '.';
        }
        $db = $this->app->db;
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $id = $db->tx(function () use ($db, $clientId, $contactId, $userId, $p, $token) {
            $db->run("UPDATE client_agreements SET status = 'replaced' WHERE client_id = ? AND status = 'sent'", [$clientId]);
            return $db->insert('client_agreements', [
                'client_id' => $clientId, 'version' => self::VERSION, 'status' => 'sent', 'contact_id' => $contactId,
                'signatory_name' => $p['contact']['name'], 'signatory_designation' => $p['contact']['designation'] ?: null, 'signatory_email' => mb_strtolower(trim((string) $p['contact']['email'])),
                'terms' => json_encode($p['terms'], JSON_UNESCAPED_UNICODE), 'body_html' => $p['body'], 'token_hash' => hash('sha256', $token),
                'sent_at' => date('Y-m-d H:i:s'), 'sent_by' => $userId,
            ]);
        });
        $a = $db->one('SELECT * FROM client_agreements WHERE id = ?', [$id]);
        $rel = $this->savePdf($a, 'sent');
        $this->emailSent($a, $p['client'], $token, $rel, $userId, $note);
        Audit::log('agreement_sent', 'client', $clientId, ['agreement' => $id, 'to' => $a['signatory_email']]);
        return $id;
    }

    public function link(string $token): string
    {
        return rtrim((string) ($this->app->config['app']['url'] ?? ''), '/') . '/agreement/' . $token;
    }

    public function markOpened(array $a): void
    {
        if (empty($a['opened_at'])) {
            $this->app->db->run('UPDATE client_agreements SET opened_at = NOW() WHERE id = ?', [$a['id']]);
        }
    }

    /**
     * The client accepts: name, designation and "authorised" are required. Dated today; the exact text is fingerprinted.
     * @return array errors by field (empty = accepted)
     */
    public function accept(array $a, string $name, string $designation, bool $authorised, string $ip, string $ua): array
    {
        $errors = [];
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $designation = trim((string) preg_replace('/\s+/u', ' ', $designation));
        if (mb_strlen($name) < 2) {
            $errors['name'] = 'Type your full name.';
        }
        if (mb_strlen($designation) < 2) {
            $errors['designation'] = 'Type your designation.';
        }
        if (!$authorised) {
            $errors['authorised'] = 'Please confirm that you are authorised to sign for your company.';
        }
        if ($a['status'] !== 'sent') {
            $errors['status'] = 'This agreement can no longer be accepted.';
        }
        if ($errors) {
            return $errors;
        }
        $now = date('Y-m-d H:i:s');
        $db = $this->app->db;
        $db->update('client_agreements', ['status' => 'accepted', 'accepted_at' => $now, 'accepted_name' => mb_substr($name, 0, 160),
            'accepted_designation' => mb_substr($designation, 0, 160), 'accepted_ip' => mb_substr($ip, 0, 45), 'accepted_ua' => mb_substr($ua, 0, 255),
            'text_hash' => self::fingerprint(self::withDate((string) $a['body_html'], $now))], (int) $a['id']);
        $a = $db->one('SELECT * FROM client_agreements WHERE id = ?', [$a['id']]);
        $rel = $this->savePdf($a, 'accepted');
        $db->run('UPDATE client_agreements SET file_path = ?, file_name = ? WHERE id = ?', [$rel, $this->fileName($a, 'accepted'), $a['id']]);
        $this->emailAccepted($a, $rel);
        Audit::log('agreement_accepted', 'client', (int) $a['client_id'], ['agreement' => (int) $a['id'], 'by' => $name]);
        return [];
    }

    /**
     * The paper route: a signed copy (PDF or picture) you upload. It is the agreement in force from now.
     * @return int|string the record's id, or the problem
     */
    public function uploadSigned(int $clientId, array $file, int $userId, ?string $signedOn = null): int|string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            return 'Choose the signed copy to upload.';
        }
        if ((int) $file['size'] > 15 * 1024 * 1024) {
            return 'That file is over 15 MB.';
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
        $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$mime] ?? null;
        if (!$ext) {
            return 'Upload a PDF, JPG or PNG.';
        }
        $db = $this->app->db;
        $dir = 'agreements';
        if (!is_dir($this->app->storage($dir))) {
            @mkdir($this->app->storage($dir), 0750, true);
        }
        $rel = $dir . '/client-' . $clientId . '-signed-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $this->app->storage($rel))) {
            return 'The file could not be saved. Try again.';
        }
        $when = $signedOn && preg_match('/^\d{4}-\d{2}-\d{2}$/', $signedOn) ? $signedOn . ' 12:00:00' : date('Y-m-d H:i:s');
        $id = $db->tx(function () use ($db, $clientId, $userId, $rel, $file, $when) {
            $db->run("UPDATE client_agreements SET status = 'replaced' WHERE client_id = ? AND status = 'sent'", [$clientId]);
            return $db->insert('client_agreements', ['client_id' => $clientId, 'version' => self::VERSION, 'status' => 'signed', 'sent_by' => $userId,
                'accepted_at' => $when, 'file_path' => $rel, 'file_name' => mb_substr(basename((string) $file['name']), 0, 190), 'text_hash' => hash_file('sha256', $this->app->storage($rel))]);
        });
        Audit::log('agreement_signed_copy', 'client', $clientId, ['agreement' => $id]);
        return $id;
    }

    /** For My day: agreements sent more than NUDGE_DAYS ago, not accepted, for a client with an open position. */
    public function waiting(): array
    {
        return $this->app->db->all("SELECT a.id, a.client_id, a.sent_at, a.signatory_name, c.name AS client FROM client_agreements a JOIN clients c ON c.id = a.client_id
            WHERE a.status = 'sent' AND a.sent_at < NOW() - INTERVAL " . self::NUDGE_DAYS . " DAY
              AND EXISTS (SELECT 1 FROM roles r WHERE r.client_id = a.client_id AND r.status = 'open' AND r.is_pool = 0)
              AND NOT EXISTS (SELECT 1 FROM client_agreements b WHERE b.client_id = a.client_id AND b.status IN ('accepted','signed') AND b.id > a.id)
            ORDER BY a.sent_at");
    }

    // ---------------------------------------------------------------- PDF and emails

    public function fileName(array $a, string $kind): string
    {
        $c = $this->client((int) $a['client_id']);
        $n = trim((string) preg_replace('/[^A-Za-z0-9 &.-]+/', '', (string) ($c['name'] ?? 'Client')));
        return self::TITLE . ' - ' . $n . ($kind === 'accepted' ? ' (accepted)' : '') . '.pdf';
    }

    /** The PDF of a frozen agreement: as sent (date to be filled), or as accepted (dated, with the acceptance record). */
    public function pdf(array $a): string
    {
        $accepted = $a['status'] === 'accepted' || ($a['accepted_at'] && $a['body_html']);
        $body = self::withDate((string) $a['body_html'], $accepted ? (string) $a['accepted_at'] : null);
        if ($accepted && $a['accepted_name']) {
            $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $rows = [
                'Accepted by' => $a['accepted_name'] . ($a['accepted_designation'] ? ', ' . $a['accepted_designation'] : ''),
                'For' => (string) ($this->client((int) $a['client_id'])['legal_name'] ?? ''),
                'Email the agreement was sent to' => $a['signatory_email'],
                'Accepted on' => date('j F Y, g:i a', strtotime((string) $a['accepted_at'])) . ' (India time)',
                'From IP address' => $a['accepted_ip'],
                'Sent by the Agency on' => date('j F Y, g:i a', strtotime((string) $a['sent_at'])),
                'Version' => self::TITLE . ' ' . $a['version'],
                'Fingerprint of the accepted text (SHA-256)' => $a['text_hash'],
            ];
            $tr = '';
            foreach ($rows as $k => $v) {
                $tr .= '<tr><td class="k">' . $e($k) . '</td><td>' . $e($v) . '</td></tr>';
            }
            $body .= '<div style="page-break-before:always"><h2>Record of acceptance</h2><p>The Client accepted this Agreement online through its personal link from the Agency. The person accepting typed their name and designation and confirmed that they are authorised to sign on behalf of the Client. The Agency\'s sending of this Agreement is its acceptance.</p><table class="schedule">' . $tr . '</table></div>';
        }
        return $this->render($body);
    }

    private function render(string $body): string
    {
        $fonts = str_replace('\\', '/', $this->app->root . '/templates/fonts');
        $logo = 'data:image/png;base64,' . base64_encode((string) file_get_contents($this->app->root . '/templates/logo.png'));
        $css = '@font-face{font-family:"Inter";font-weight:normal;src:url("' . $fonts . '/Inter-Regular.ttf") format("truetype")}
            @font-face{font-family:"Inter";font-weight:bold;src:url("' . $fonts . '/Inter-Bold.ttf") format("truetype")}
            body{font-family:"Inter","DejaVu Sans",sans-serif;font-size:10.5px;line-height:1.5;color:#2A2238;margin:0}
            @page{margin:34px 44px 46px}
            .head{width:100%;border-bottom:3px solid #D8B36A;margin-bottom:14px} .head td{vertical-align:middle} .head .r{text-align:right;font-size:8.5px;color:#573A73;line-height:1.4}
            .agr-title{font-size:17px;color:#320A67;text-align:center;letter-spacing:1px;margin:6px 0 14px}
            h2{font-size:11.5px;color:#320A67;margin:14px 0 4px}
            p{margin:0 0 7px} .cl{padding-left:30px;text-indent:-30px} .cl .n{display:inline-block;width:30px;text-indent:0}
            .sigs{width:100%;margin-top:14px;border-collapse:collapse} .sigs td{width:50%;vertical-align:top;padding-right:18px} .sigs .for{font-weight:bold} .sigs .line{border-bottom:1px solid #6E6780;height:34px;margin-bottom:8px} .sigs p{margin:0 0 4px}
            .sched{page-break-before:always;text-align:center;font-size:13px}
            .schedule{width:100%;border-collapse:collapse;margin-top:8px} .schedule td{border:1px solid #DCD3E8;padding:7px 9px;vertical-align:top} .schedule .k{width:34%;background:#F4EFFB;font-weight:bold;color:#320A67}
            .foot{position:fixed;bottom:-30px;left:0;right:0;text-align:center;font-size:7.5px;color:#6E6780;border-top:1px solid #E7E2EF;padding-top:3px}';
        $a = self::AGENCY;
        $head = '<table class="head"><tr><td><img src="' . $logo . '" style="height:38px"></td><td class="r">' . htmlspecialchars($a['name']) . '<br>CIN ' . $a['cin'] . ' · GSTIN ' . $a['gstin'] . '<br>www.eshcolglobal.com · +91 81228 12340</td></tr></table>'
            . '<div class="foot">' . self::TITLE . ' ' . self::VERSION . ' · ' . htmlspecialchars($a['name']) . '</div>';
        $d = new \Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isPhpEnabled' => false, 'isJavascriptEnabled' => false,
            'chroot' => $this->app->root . '/templates', 'tempDir' => $this->app->storage('uploads-tmp'), 'fontDir' => $this->app->storage('pdf-fonts'), 'fontCache' => $this->app->storage('pdf-fonts')]);
        if (!is_dir($this->app->storage('pdf-fonts'))) {
            @mkdir($this->app->storage('pdf-fonts'), 0750, true);
        }
        $d->loadHtml('<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . $css . '</style></head><body>' . $head . $body . '</body></html>', 'UTF-8');
        $d->setPaper('A4');
        $d->render();
        return (string) $d->output();
    }

    /** Saves the PDF in storage and returns its path there. */
    private function savePdf(array $a, string $kind): string
    {
        $dir = 'agreements';
        if (!is_dir($this->app->storage($dir))) {
            @mkdir($this->app->storage($dir), 0750, true);
        }
        $rel = $dir . '/client-' . (int) $a['client_id'] . '-agreement-' . (int) $a['id'] . '-' . $kind . '.pdf';
        file_put_contents($this->app->storage($rel), $this->pdf($a));
        return $rel;
    }

    private function owner(?int $userId): array
    {
        $db = $this->app->db;
        return ($userId ? $db->one('SELECT name, title, mobile, email, role FROM users WHERE id = ?', [$userId]) : null)
            ?: ($db->one("SELECT name, title, mobile, email, role FROM users WHERE role = 'owner' ORDER BY id LIMIT 1") ?: ['name' => 'Eshcol Global']);
    }

    private function mail(string $to, string $toName, string $subject, array $paras, ?array $button, array $u, array $attach, ?int $userId, string $small = ''): void
    {
        $esc = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $first = trim((string) strtok($toName, ' '));
        $font = 'font-family:Calibri, Arial, Helvetica, sans-serif; font-size:15px; line-height:22px; color:#222222;';
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head><body style="margin:0; padding:16px; background:#FFFFFF;">'
            . '<div style="' . $font . ' max-width:600px;"><p style="margin:0 0 14px 0;">' . ($first !== '' ? $esc($first) . ',' : 'Hello,') . '</p>'
            . implode('', array_map(fn ($p) => '<p style="margin:0 0 14px 0;">' . $esc($p) . '</p>', $paras))
            . ($button ? '<p style="margin:6px 0 18px 0;"><a href="' . $esc($button[1]) . '" style="display:inline-block; padding:11px 20px; background:#5B2C93; color:#FFFFFF; text-decoration:none; border-radius:6px; font-weight:bold; font-size:15px; font-family:Arial, Helvetica, sans-serif;">' . $esc($button[0]) . '</a></p>' : '')
            . signature_html($u)
            . ($small !== '' ? '<p style="margin:22px 0 0 0; color:#8A8396; font-size:12px; line-height:17px;">' . $esc($small) . '</p>' : '') . '</div></body></html>';
        $text = ($first !== '' ? "$first," : 'Hello,') . "\n\n" . implode("\n\n", $paras) . ($button ? "\n\n{$button[0]}: {$button[1]}" : '') . "\n\nRegards,\n" . implode("\n", signature_lines($u)) . ($small !== '' ? "\n\n$small" : '') . "\n";
        (new Mailer($this->app))->enqueue(['kind' => 'agreement', 'to_email' => $to, 'to_name' => $toName, 'subject' => $subject, 'html' => $html, 'text' => $text,
            'priority' => 5, 'created_by' => $userId, 'meta' => ['attachments' => $attach]]);
    }

    private function emailSent(array $a, array $client, string $token, string $rel, int $userId, string $note): void
    {
        $paras = array_values(array_filter([
            trim($note),
            'Please find attached our Recruitment Service Agreement for ' . ((string) $client['legal_name'] ?: $client['name']) . ', with the commercial terms we discussed in its Schedule.',
            'You can read and accept it online with the button below. It takes a minute: type your name and designation, confirm that you are authorised to sign, and press Accept. We will then email both of us the accepted copy for our records.',
            'If you would rather sign on paper, please print the attached copy, sign it and email us a scan.',
        ]));
        $this->mail((string) $a['signatory_email'], (string) $a['signatory_name'], self::TITLE . ' - Eshcol Global', $paras, ['Read and accept the agreement', $this->link($token)],
            $this->owner($userId), [['path' => $rel, 'name' => $this->fileName($a, 'sent')]], $userId, 'This link is personal to you: please do not forward it.');
    }

    private function emailAccepted(array $a, string $rel): void
    {
        $client = $this->client((int) $a['client_id']);
        $cname = (string) ($client['legal_name'] ?: $client['name']);
        $u = $this->owner((int) $a['sent_by'] ?: null);
        $this->mail((string) $a['signatory_email'], (string) $a['signatory_name'], self::TITLE . ' accepted - Eshcol Global',
            ['Thank you for accepting our Recruitment Service Agreement for ' . $cname . '. The accepted copy is attached for your records.', 'We look forward to working with you.'],
            null, $u, [['path' => $rel, 'name' => $this->fileName($a, 'accepted')]], null);
        $url = rtrim((string) ($this->app->config['app']['url'] ?? ''), '/') . '/clients/' . (int) $a['client_id'] . '#agreement';
        $m = new Mailer($this->app);
        foreach ($this->app->db->all("SELECT email, name FROM users WHERE is_active = 1 AND role = 'owner'") as $o) {
            $m->enqueue(['kind' => 'client_reply', 'to_email' => $o['email'], 'to_name' => $o['name'], 'subject' => 'Agreement accepted: ' . $client['name'],
                'html' => '<p style="font-family:Arial, sans-serif; font-size:15px;">' . htmlspecialchars($a['accepted_name'] . ($a['accepted_designation'] ? ', ' . $a['accepted_designation'] : '')) . ' accepted the Recruitment Service Agreement for ' . htmlspecialchars($cname) . ' on ' . date('j M Y, g:i a', strtotime((string) $a['accepted_at'])) . '. The accepted copy is attached.</p><p><a href="' . htmlspecialchars($url) . '">Open the client in Eshcol Recruit</a></p>',
                'text' => $a['accepted_name'] . " accepted the Recruitment Service Agreement for $cname. Open: $url\n", 'priority' => 15,
                'meta' => ['attachments' => [['path' => $rel, 'name' => $this->fileName($a, 'accepted')]]]]);
        }
    }
}
