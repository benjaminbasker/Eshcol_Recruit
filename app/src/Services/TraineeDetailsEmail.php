<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * The Trainee Technicians full-details email, sent by itself (Benjamin, 21 Dec 2026; wording approved in
 * D:/OneDrive/Claude/Eshcol/Eshcol_Trainee_Technicians_Interest_Emails_Freshers_Experienced_21Dec2026.md).
 *
 * Two versions, one per position (his change the same day: someone with 1 year 11 months must not see the higher pay
 * of a position they are not on): Freshers (HIN-0269) and Experienced (HIN-0270), each with only its own pay and
 * who it is for. A person gets the version of the position they are decided on (see due()), once.
 * It carries the employer, the plant (HINE named, his choice), the role, the salary, hours, benefits and how to say they are
 * interested, with the position's and the client's files attached. People turned down on that position
 * do not (screening runs as the CV comes in, so an hour later it has decided); nor anyone who withdrew or was
 * selected on either position, nor anyone who can't be written to, nor the people on the skip list (trainee_details_skip).
 * A new applicant gets it at least an hour after applying, so it never lands on top of the thank-you email. A few a run, 8 am to 8 pm, through the email queue. Setting trainee_details_auto = 0 stops it.
 */
final class TraineeDetailsEmail
{
    public const PER_RUN = 25;
    public const WAIT_MINUTES = 60;

    public const BODY = <<<'TXT'
Dear {first},

Thank you for your application for the position of Trainee Technician. We are pleased to share the complete details of the role below, so that you can make an informed decision. We would be grateful if you could confirm your interest by replying to this email.

1. About the employer
You will be employed by Eshcol Global Services Private Limited, on our payroll, on a fixed-term contract. Eshcol is an HR services company based in Chennai. We issue your appointment letter, pay your salary, Provident Fund, bonus and medical insurance on time every month, and remain your point of contact throughout your employment.

2. Place of work
You will work full time at the plant of HINE Hydraulics India, in Thiruvallur district, about 35 km west of Chennai Central. HINE India has operated in India since 2011 and is part of Spain's HINE Group, which has designed and built hydraulic and cooling systems for industry and renewable energy since 1974. Both company profiles are attached.

3. The role
This is a hands-on shop-floor role in one of three areas:
- Assembly and testing: assembling and testing hydraulic units according to work instructions
- Quality: inspecting parts and finished units, and completing quality, process and pre-delivery inspection (PDI) check sheets
- Warehouse: receiving, storing and issuing materials, and keeping stock records accurate

You will also keep the workplace safe, follow 5S standards and report any quality or safety concern promptly. Training is provided from the first day.

Please note that this is not a design, software or electronics-development role. It suits engineers and diploma holders who enjoy practical, mechanical work.

4. Who this position is for
{who}

5. Salary
{pay}

In-hand pay is after your Provident Fund contribution. The CTC includes the employer's PF, bonus and medical insurance. Overtime is paid at double wages. The final figure is confirmed in your offer letter.

6. Working hours
- 5 days a week: Monday to Friday, 8:30 am to 5:50 pm
- Saturday and Sunday off, every week

7. Benefits
- Provident Fund (PF) and statutory bonus
- Medical insurance of ₹1 lakh (self)
- Leave benefits
- Free breakfast and lunch at the plant
- Free transport from pick-up points in the city
- Free uniform
- Learning and skill development on the job
- Accommodation is not provided

8. Terms of the contract
The full terms are set out in the offer letter, which you will receive and read before accepting. Please note that we cannot promise that the position will become permanent; that decision rests with the employer.

9. Confirming your interest
If you are interested, please reply to this email with:
1. "Yes, I am interested"
2. The earliest date you could join
3. The area you would travel from, so that we can tell you the nearest pick-up point{form}

If the role is not suitable for you, a one-line reply is welcome. We will close your application courteously and keep your profile for future opportunities.

We look forward to hearing from you.
TXT;

    /** The two versions (Benjamin, 21 Dec 2026): a separate email for each position, each with only its own pay. */
    public const VARIANTS = [
        'fresh' => [
            'subject' => 'Trainee Technician (Freshers), Thiruvallur: full details of the role, salary and benefits',
            'who' => "- B.E. / B.Tech freshers, or with up to 2 years of experience\n- Diploma holders who are freshers, or with less than 4 years of experience\n- Branches: Mechanical, EEE, Electrical, Mechatronics, Electromechanical, ECE, EIE, Electrical & Computer, Production / Manufacturing, Industrial\n- Candidates from any district are welcome if willing to relocate to Chennai / Thiruvallur",
            'pay' => "- Monthly gross: ₹21,500\n- In hand each month: about ₹19,500\n- Annual CTC: about ₹3,03,000",
        ],
        'exp' => [
            'subject' => 'Trainee Technician (Experienced), Thiruvallur: full details of the role, salary and benefits',
            'who' => "- B.E. / B.Tech with 2 years of experience or more\n- Diploma holders with 4 to 5 years of experience\n- Branches: Mechanical, EEE, Electrical, Mechatronics, Electromechanical, ECE, EIE, Electrical & Computer, Production / Manufacturing, Industrial\n- Experience in assembly, quality or warehouse work is an advantage\n- Candidates from any district are welcome if willing to relocate to Chennai / Thiruvallur",
            'pay' => "- Monthly gross: ₹23,200\n- In hand each month: about ₹21,200\n- Annual CTC: about ₹3,27,000",
        ],
    ];

    public function __construct(private readonly App $app)
    {
    }

    public static function enabled(App $app): bool
    {
        return $app->setting('trainee_details_auto', '1') === '1';
    }

    /** Which version a position gets: "(Experienced)" in its title, else freshers. */
    public static function variant(string $title): string
    {
        return stripos($title, 'experienced') !== false ? 'exp' : 'fresh';
    }

    /**
     * The email for one version, before the first name goes in. With $formLink (they are still waiting for their details,
     * 21 Dec 2026) section 9 also asks them to complete their details form, with their own link.
     * @return array{0: string, 1: string} subject, body
     */
    public static function email(string $variant, ?string $formLink = null): array
    {
        $v = self::VARIANTS[$variant] ?? self::VARIANTS['fresh'];
        $form = $formLink ? "\n\nTo take your application forward, please also complete your details on this short form (about 3 minutes on your phone):\n$formLink" : '';
        return [$v['subject'], str_replace(['{who}', '{pay}', '{form}'], [$v['who'], $v['pay'], $form], self::BODY)];
    }

    /** Candidate ids never to send it to (Benjamin's list). */
    private function skip(): array
    {
        return array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) $this->app->setting('trainee_details_skip', '')) ?: [])));
    }

    /**
     * Who is due now, with their position. A person gets the email of the position they are decided on: the one trainee
     * position where they are in play (an active stage). With none in play, a single trainee position at a hold stage
     * (Future requirement, backup) counts; on both and undecided, nothing goes until one is decided. Once on a
     * position's version, never that version again; moved to the other position later, they get the other one.
     * @return list<array{candidate_id: int, role_id: int, variant: string}>
     */
    public function due(int $limit = self::PER_RUN, ?array $only = null): array
    {
        $db = $this->app->db;
        $skip = $this->skip();
        $onlySql = $only !== null ? ' AND a.candidate_id IN (' . (implode(',', array_map('intval', $only)) ?: '0') . ')' : ''; // tests
        $rows = $db->all("SELECT a.id, a.candidate_id, a.role_id, a.applied_at, r.title, s.kind, s.name AS stage FROM applications a
            JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id JOIN candidates c ON c.id = a.candidate_id
            WHERE r.title LIKE ? AND r.status = 'open' AND r.is_pool = 0
              AND c.email IS NOT NULL AND c.email <> '' AND COALESCE(c.do_not_contact, 0) = 0 AND c.removal_requested_at IS NULL$onlySql
            ORDER BY a.applied_at, a.id", [TraineeTechAck::TITLE_PREFIX . '%']);
        $by = [];
        foreach ($rows as $r) {
            $by[(int) $r['candidate_id']][] = $r;
        }
        $subjects = array_column(self::VARIANTS, 'subject');
        $sentTo = [];
        if ($by) {
            $in = implode(',', array_keys($by));
            foreach ($db->all("SELECT candidate_id, subject FROM candidate_messages WHERE direction = 'out' AND candidate_id IN ($in) AND subject IN (?, ?)", $subjects) as $m) {
                $sentTo[(int) $m['candidate_id']][$m['subject']] = true;
            }
        }
        $cut = date('Y-m-d H:i:s', time() - self::WAIT_MINUTES * 60);
        $out = [];
        foreach ($by as $cid => $apps) {
            if (in_array($cid, $skip, true) || array_filter($apps, fn ($a) => $a['kind'] === 'success' || $a['stage'] === 'Withdrew')) {
                continue;
            }
            $live = array_values(array_filter($apps, fn ($a) => $a['kind'] === 'active'));
            $held = array_values(array_filter($apps, fn ($a) => $a['kind'] === 'hold'));
            $pick = count($live) === 1 ? $live[0] : (!$live && count($held) === 1 && count(array_filter($apps, fn ($a) => $a['kind'] !== 'fail')) === 1 ? $held[0] : null);
            if (!$pick || (string) $pick['applied_at'] > $cut) {
                continue;
            }
            $variant = self::variant((string) $pick['title']);
            if (isset($sentTo[$cid][self::VARIANTS[$variant]['subject']])) {
                continue;
            }
            $out[] = ['candidate_id' => $cid, 'role_id' => (int) $pick['role_id'], 'variant' => $variant, 'application_id' => (int) $pick['id'], 'waiting' => $pick['kind'] === 'active' && Questionnaires::waitingStage((string) $pick['stage'])];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** Send to those due. Returns a line for the cron log. */
    public function run(int $limit = self::PER_RUN, ?array $only = null): string
    {
        $db = $this->app->db;
        $owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
        if (!$owner) {
            return 'no owner user';
        }
        $M = new CandidateMessages($this->app);
        $B = new BulkMessage($this->app);
        $files = [];
        $sent = ['fresh' => 0, 'exp' => 0];
        $skipped = 0;
        foreach ($this->due($limit, $only) as $d) {
            $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$d['candidate_id']]);
            if (!$c || Contact::silenced($c) || !filter_var((string) $c['email'], FILTER_VALIDATE_EMAIL)) {
                $skipped++;
                continue;
            }
            if (!isset($files[$d['role_id']])) {
                $role = $db->one('SELECT * FROM roles WHERE id = ?', [$d['role_id']]);
                $files[$d['role_id']] = $role ? array_values(array_filter(array_map(fn ($doc) => Documents::attachment($doc, Documents::KINDS[$doc['kind']] === 'Other' ? '' : Documents::KINDS[$doc['kind']]), $B->docs($role)))) : [];
            }
            $link = null;
            if ($d['waiting']) {
                try {
                    $link = (new Questionnaires($this->app))->linkFor($d['application_id']);
                } catch (\Throwable) {
                }
            }
            [$subject, $body] = self::email($d['variant'], $link);
            $r = $M->send((int) $c['id'], $owner, $subject, BulkMessage::personalise($body, $c), null, [], $files[$d['role_id']], false);
            $r['ok'] ? $sent[$d['variant']]++ : $skipped++;
        }
        $n = $sent['fresh'] + $sent['exp'];
        if ($n || $skipped) {
            Audit::log('trainee_details_email', 'role', 0, ['freshers' => $sent['fresh'], 'experienced' => $sent['exp'], 'skipped' => $skipped]);
        }
        return $n || $skipped ? "trainee details email: $n queued ({$sent['fresh']} freshers, {$sent['exp']} experienced)" . ($skipped ? ", $skipped skipped" : '') : '';
    }
}
