<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * WhatsApp welcome message and keyword replies (12 Dec 2026). The wording is the one Benjamin approved on 4 Dec (v2,
 * Eshcol_WhatsApp_Auto_Replies_Draft_04Dec2026.md), meant for WABridge's Auto Reply, which never appeared. Built in
 * Recruit instead, so it works with any provider: every incoming WhatsApp comes through the webhook (WaInbox), and the
 * reply goes back as a free message (their message opens WhatsApp's 24-hour window).
 *
 * His choices (12 Dec 2026):
 *  - Numbers not in Recruit ("strangers") get the welcome message on their first message, or when they write hi /
 *    hello / menu / start; and a keyword reply when any listed word is in their message (first in the order below).
 *  - Candidates already in Recruit get a keyword reply only when their whole message is a keyword ("JOBS", "FEE",
 *    "TEAM"); anything longer is left to Claude's answers (AutoAnswers), which know their own details. No welcome.
 *  - Outside office hours (Monday to Saturday, 9 am to 6 pm), a stranger whose message matches nothing gets the
 *    "office is closed" note, once a day, only if nothing else went to them that day.
 * Always: STOP wins (WaInbox turns WhatsApp off; the polite confirmation goes once). Never to a candidate with WhatsApp
 * off, red-listed, do not contact or asked to be removed. Each reply at most once a day per person, and at most
 * MAX_PER_DAY replies of any kind a day to one number. After TEAM, nothing automatic goes to that chat for 24 hours,
 * Claude's answers included. Client words (HIRE and the rest) also show on My day.
 */
final class WaAutoReply
{
    public const SETTING = 'wa_auto_reply';
    public const MAX_PER_DAY = 4;
    public const PAUSE_HOURS = 24;
    public const LINKEDIN = 'Follow us on LinkedIn: https://www.linkedin.com/company/eshcolglobal';
    /** A stranger's message this long goes to Claude, not to a keyword inside it. */
    public const LONG_WORDS = 5;

    /** Prospective clients: shown on My day. */
    public const CLIENT = ['HIRE', 'STAFFING', 'PAYROLL', 'HR', 'TRAINING', 'RETENTION', 'PRICE', 'PROPERTY', 'MANAGE', 'LEASE', 'BUYSELL'];

    /** Greetings: the welcome message, when they are the whole message. */
    public const GREETINGS = ['hi', 'hello', 'hii', 'hiii', 'hai', 'hey', 'menu', 'start', 'hello sir', 'hi sir', 'good morning', 'good afternoon', 'good evening'];

    /** Template buttons (exact text only): a short reply of their own, never the welcome. */
    public const BUTTONS = [
        'yes, please call me' => "Thank you. We'll call you in the time we mentioned. Please keep your phone close by.",
        'another time, please' => "No problem. Please reply with a day and time that suits you, and we'll try to call you then.",
        'yes, i will attend' => 'Thank you for confirming. We look forward to speaking with you. If anything changes, please message us here.',
        "yes, i'm interested" => "Thank you. We've noted your interest, and we'll be in touch about the next step.",
    ];

    /**
     * Keywords in the order that decides when two appear (approved: STOP, REMOVE, TEAM, button taps, then the rest).
     * Words match whole words, any case. Words marked whole-only never match inside a longer message.
     */
    public const KEYWORDS = [
        'STOP' => ['stop', 'unsubscribe', 'opt out', 'optout', 'stop all'],
        'REMOVE' => ['remove', 'delete', 'remove my details', 'delete my data', 'delete my details', 'remove my data'],
        'TEAM' => ['team', 'human', 'person', 'agent', 'talk', 'call me', 'help', 'speak'],
        'FEE' => ['fee', 'fees', 'deposit', 'registration', 'scam', 'fake', 'fraud', 'genuine', 'real', 'pay', 'payment'],
        'JOBS' => ['jobs', 'job', 'vacancy', 'vacancies', 'opening', 'openings', 'career', 'careers', 'work', 'fresher', 'apply', 'cv', 'resume', 'biodata', 'salary'],
        'APPLIED' => ['applied', 'status', 'application', 'update', 'any update', 'result', 'selected', 'shortlisted'],
        'INTERVIEW' => ['interview', 'venue', 'timing', 'date', 'call letter'],
        'HIRE' => ['hire', 'hiring', 'recruit', 'recruitment', 'recruiter', 'headhunt', 'headhunting', 'candidates', 'profiles', 'resources', 'requirement', 'position', 'opening to fill'],
        'STAFFING' => ['staffing', 'contract', 'contract staff', 'temporary', 'temp', 'manpower', 'deputation', 'third party', 'third-party payroll', 'on our payroll'],
        'PAYROLL' => ['payroll', 'outsourcing', 'outsource', 'hr outsourcing', 'compliance', 'statutory', 'pf', 'esi', 'labour law'],
        'TRAINING' => ['training', 'workshop', 'coaching', 'leadership', 'soft skills', 'communication', 'development'],
        'RETENTION' => ['attrition', 'retention', 'engagement', 'employee survey', 'people leaving'],
        'HR' => ['hr', 'consulting', 'consultant', 'policy', 'policies', 'handbook', 'appraisal', 'performance', 'kra', 'kpi', 'salary structure', 'compensation', 'organisation', 'org structure'],
        'PRICE' => ['price', 'pricing', 'quote', 'quotation', 'proposal', 'charges', 'rates', 'cost', 'commercials', 'terms'],
        'MANAGE' => ['property management', 'manage', 'tenant', 'rent collection', 'maintenance', 'caretaker'],
        'LEASE' => ['lease', 'leasing', 'rent', 'rental', 'to let', 'to-let', 'tenant wanted', 'house for rent', 'office space'],
        'BUYSELL' => ['buysell', 'buy', 'sell', 'sale', 'selling', 'buying', 'purchase', 'plot', 'land', 'flat for sale', 'investment'],
        'PROPERTY' => ['property', 'properties', 'estate', 'real estate', 'nri'],
        'BROCHURE' => ['brochure', 'profile', 'company profile', 'services', 'about', 'about you', 'who are you'],
        'CONTACT' => ['contact', 'address', 'office', 'location', 'where', 'visit', 'meet', 'meeting', 'appointment', 'email', 'phone', 'number'],
    ];

    /** Never matched inside a longer message (too common, or must be meant on its own). */
    private const WHOLE_ONLY = ['STOP' => true, 'REMOVE' => ['remove', 'delete'], 'JOBS' => ['work']];

    /** @var null|callable(string $to, string $text): ?string for tests: sends a free WhatsApp, returns an error or null */
    public static $sender = null;
    /** @var null|int for tests: the time "now" */
    public static ?int $now = null;

    public function __construct(private readonly App $app)
    {
    }

    public static function enabled(App $app): bool
    {
        return $app->setting(self::SETTING, '1') === '1';
    }

    /** The approved texts (WhatsApp bold is *one star*). */
    public static function text(string $key): string
    {
        $L = self::LINKEDIN;
        return match ($key) {
            'WELCOME' => "Hello, and welcome to *Eshcol Global* 👋\nWe're an HR, recruitment and property services firm in Chennai.\n\n"
                . "*Looking for a job?* See all our openings and apply here: https://www.eshcolglobal.com/jobs/\n\n"
                . "*Looking to hire, or need HR or property services?* Reply with one word:\n*HIRE* · *STAFFING* · *PAYROLL* · *HR* · *TRAINING* · *PROPERTY*\n\n"
                . "Or reply *TEAM* to talk to a person.\n$L",
            'JOBS' => "All our current openings are on our website, each with its own page and a quick apply form:\nhttps://www.eshcolglobal.com/jobs/\n"
                . "You can also send your CV here as a PDF or Word file, or email it to *resume@eshcolglobal.com* with the job title in the subject.\n"
                . 'New jobs go on LinkedIn first: https://www.linkedin.com/company/eshcolglobal',
            'APPLIED' => "Thank you for applying. Here's what happens:\n1️⃣ You get a thank-you email as soon as your CV reaches us.\n"
                . "2️⃣ If we need a few more details, the email has a short form. Please fill it in; it helps us match you.\n"
                . "3️⃣ If your profile fits, we'll contact you about the next step.\n\n"
                . "We receive many applications, so we may not be able to reply to everyone. Please check your email, including the spam folder.\n$L",
            'INTERVIEW' => "The interview details (date, time and place) are in the email or WhatsApp we sent you. If you can't find them, reply *TEAM* with your name and the job, and we'll help.\n$L",
            'FEE' => "✅ *Eshcol Global never charges job seekers.* No registration fee, no training fee, no deposit, nothing, at any stage.\n"
                . "Our messages come only from this number (+91 81228 12340), and our emails only from *@eshcolglobal.com* addresses.\n"
                . "If anyone asks you for money in our name, please don't pay. Tell us here.\n"
                . "Eshcol Global Services Private Limited, Chennai (CIN U74999TN2017PTC117639).\n$L",
            'HIRE' => "Thank you for considering Eshcol Global. We find people who fit the role, the team and the business, from freshers to senior roles, in Chennai and across India. We handle sourcing, screening and the offer, with a replacement guarantee.\n"
                . "More: https://www.eshcolglobal.com/recruitment-services/\n\nTo get started, please reply with:\n• your company name and city\n• the role(s) and how many people\n• experience and budget, if known\n• when you need them to join\n"
                . 'Our Director, Benjamin Basker, will get back to you.',
            'STAFFING' => "We provide contract and temporary staff, screened and in place fast. They work at your site on our payroll, with salary, PF, ESI, benefits and compliance handled by us.\n"
                . "More: https://www.eshcolglobal.com/staffing-services/\n\nPlease reply with your company name, the roles, how many people, the location and for how long. Our Director, Benjamin Basker, will get back to you.",
            'PAYROLL' => "We can run your HR function for you: payroll, statutory compliance (PF, ESI and more), HR operations and hiring, with an NDA as standard.\n"
                . "More: https://www.eshcolglobal.com/hr-outsourcing/\n\nPlease reply with your company name and roughly how many employees you have. Our Director, Benjamin Basker, will get back to you.",
            'HR' => "We help companies set up and improve HR: policies, performance management, salary structures, engagement and organisation design, from first review to putting it in place.\n"
                . "More: https://www.eshcolglobal.com/hr-solutions/\n\nPlease tell us briefly what you need help with, and our Director, Benjamin Basker, will get back to you.",
            'TRAINING' => "We run customised training: leadership, management, communication and functional skills, through workshops and coaching.\n"
                . "More: https://www.eshcolglobal.com/training-development/\n\nPlease reply with the topic, the team size and the location. Our Director, Benjamin Basker, will get back to you.",
            'RETENTION' => "We help reduce attrition: engagement surveys, manager effectiveness, recognition and work on who is at risk of leaving.\n"
                . "More: https://www.eshcolglobal.com/employee-engagement-retention/\n\nPlease tell us a little about your team and what you're seeing, and our Director, Benjamin Basker, will get back to you.",
            'PRICE' => "Every requirement is different, so we send a proposal once we understand what you need. Please reply with your company name, the service you're looking for, and the details (roles, numbers, location or property). Our Director, Benjamin Basker, will send you a proposal.",
            'BROCHURE' => "Here is our HR services brochure: https://www.eshcolglobal.com/downloads/Eshcol-HR-Services-Brochure.pdf\n"
                . "About us: https://www.eshcolglobal.com/about-our-company/\nAll our HR services: https://www.eshcolglobal.com/human-resources-services/\n"
                . 'Property services: https://www.eshcolglobal.com/estate-management-services/',
            'PROPERTY' => "We look after property in Chennai and across India. Reply with one word:\n*MANAGE*: property management (tenants, rent, maintenance, NRI owners)\n"
                . "*LEASE*: renting out or renting a property\n*BUYSELL*: buying or selling a property\nMore: https://www.eshcolglobal.com/estate-management-services/",
            'MANAGE' => "We manage property for owners, including NRI owners: tenant screening, rent collection, inspections and maintenance.\nMore: https://www.eshcolglobal.com/property-management/\n\n"
                . "Please reply with the area, the type of property (flat, house, commercial) and what you need. We'll get back to you.",
            'LEASE' => "We handle leasing for owners and tenants, residential and commercial: marketing, tenant screening, negotiation and documentation.\nMore: https://www.eshcolglobal.com/leasing-property/\n\n"
                . "Please reply with the area, the type of property and your budget or expected rent. We'll get back to you.",
            'BUYSELL' => "We guide buyers and sellers from start to registration: market analysis, inspections, negotiation and paperwork.\nMore: https://www.eshcolglobal.com/buying-selling-property/\n\n"
                . "Please reply with whether you're buying or selling, the area, the type of property and your budget or price. We'll get back to you.",
            'CONTACT' => "*Eshcol Global Services Private Limited*\n#714A, Cabin # 3, Spencer Plaza, 7th Floor, Phase-II, #769, Anna Salai, Thousand Lights, Chennai - 600 002, Tamil Nadu, India\n"
                . "📞 +91 81228 12340 · ✉️ support@eshcolglobal.com\nWe're open Monday to Saturday, 9:00 am to 6:00 pm. Meetings by appointment: reply *TEAM* to fix a time.\nhttps://www.eshcolglobal.com/contact-us/",
            'TEAM' => "Thank you. Please type your question in one message, and someone from our team will reply here.\nWe're available Monday to Saturday, 9:00 am to 6:00 pm.",
            'REMOVE' => "We've noted your request, and we'll send you a link here to delete your details. To stop WhatsApp messages only, reply *STOP*.",
            'STOP' => "You won't receive any more WhatsApp messages from us. If you change your mind, just message us here.",
            'CLOSED' => "Thank you for your message. Our office is closed now (we're open Monday to Saturday, 9:00 am to 6:00 pm). We'll reply when we're back.\nLooking for a job? https://www.eshcolglobal.com/jobs/",
            default => self::BUTTONS[strtolower(substr($key, 7))] ?? '',
        };
    }

    /** How many words a message has. Pure. */
    public static function words(string $t): int
    {
        return count(preg_split('/\s+/u', trim((string) preg_replace("/[^\p{L}\p{N}\s'\x{2019}]+/u", ' ', $t)), -1, PREG_SPLIT_NO_EMPTY));
    }

    /** Lower case, curly quotes straightened, spaces squeezed, outer punctuation off. Pure. */
    public static function norm(string $t): string
    {
        $t = mb_strtolower(str_replace(["\u{2019}", "\u{2018}"], "'", $t));
        $t = (string) preg_replace('/\s+/u', ' ', $t);
        return trim($t, " .,!?\t\n\r'\"*");
    }

    /**
     * Which reply a message asks for, or null. Pure.
     * $whole: candidates, whose whole message must be the keyword; otherwise any listed word in it counts.
     */
    public static function match(string $body, string $kind = 'text', bool $whole = false): ?string
    {
        $n = self::norm($body);
        if ($n === '') {
            return null;
        }
        // Their whole message: a keyword (its own name or one of its words), in order.
        foreach (self::KEYWORDS as $k => $words) {
            if ($n === strtolower($k) || in_array($n, $words, true)) {
                return $k;
            }
        }
        // A template button's exact text (tapped, or typed the same): its own short reply.
        if (isset(self::BUTTONS[$n])) {
            return 'BUTTON:' . $n;
        }
        if (in_array($n, self::GREETINGS, true)) {
            return 'WELCOME';
        }
        if ($whole || $kind === 'button') {
            return null;
        }
        // Inside a longer message: phrases first ("real estate" is PROPERTY, not FEE's "real"; "opening to fill" is
        // HIRE, not JOBS's "opening"), then single words, each pass in the order above. STOP, the bare remove/delete
        // and "work" only ever as the whole message.
        foreach ([true, false] as $phrases) {
            foreach (self::KEYWORDS as $k => $words) {
                $skip = self::WHOLE_ONLY[$k] ?? [];
                if ($skip === true) {
                    continue;
                }
                foreach ($words as $w) {
                    if (in_array($w, $skip, true) || (preg_match('/[\s-]/', $w) === 1) !== $phrases) {
                        continue;
                    }
                    if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $n)) {
                        return $k;
                    }
                }
            }
        }
        return null;
    }

    /** Monday to Saturday, 9 am to 6 pm (the app's time zone, India). */
    public static function officeOpen(?int $t = null): bool
    {
        $t ??= self::$now ?? time();
        $dow = (int) date('N', $t);
        $h = (int) date('G', $t);
        return $dow <= 6 && $h >= 9 && $h < 18;
    }

    private function now(): int
    {
        return self::$now ?? time();
    }

    private function since(int $hours): string
    {
        return date('Y-m-d H:i:s', $this->now() - $hours * 3600);
    }

    /** Has a TEAM request paused automatic replies to this number (auto replies and Claude's answers)? */
    public function paused(string $number): bool
    {
        return (bool) $this->app->db->col("SELECT 1 FROM wa_auto_replies WHERE from_number = ? AND keyword = 'TEAM' AND status = 'sent' AND created_at > ? LIMIT 1",
            [$number, $this->since(self::PAUSE_HOURS)]);
    }

    /**
     * One incoming typed message or button tap, after WaInbox stored it (and, for a candidate, after WaReplies).
     * $number: the last 10 digits. $done: what WaReplies did ('' for a stranger). $stopped: WaInbox just turned
     * WhatsApp off for this STOP. Returns the keyword replied with, or '' (nothing sent).
     */
    public function handle(string $number, ?int $candidateId, string $kind, string $body, ?int $inboxId = null, string $done = '', bool $stopped = false): string
    {
        if (!self::enabled($this->app) || $number === '' || preg_match('/^0+$/', $number)) {
            return '';
        }
        $db = $this->app->db;
        $c = $candidateId ? $db->one('SELECT * FROM candidates WHERE id = ?', [$candidateId]) : null;
        // A stranger's longer message (5 words or more) is read by Claude (StrangerAnswers, 12 Dec 2026), not matched on
        // one word in it: "Payment link shared over your mail" is a supplier, not a FEE question. The welcome still goes
        // on a first message. Without Claude, the keyword replies work as before.
        $key = self::match($body, $kind, $c !== null || (self::words($body) >= self::LONG_WORDS && StrangerAnswers::enabled($this->app)));
        if (in_array($done, ['removal_link_sent', 'removal_asked'], true)) {
            return ''; // WaReplies already answered a removal request with their own link
        }
        if ($key === 'REMOVE' && $c) {
            return ''; // a candidate's removal goes through WaReplies (their own link), never this
        }
        if ($key === 'STOP') {
            // STOP always wins: the polite confirmation, once a day, even though WhatsApp is now off for them.
            return $this->sentToday($number, 'STOP') ? '' : $this->send($number, $c, 'STOP', $body, $inboxId);
        }
        if ($c && (Contact::silenced($c) || !empty($c['whatsapp_off']) || !empty($c['red_listed_at']))) {
            return '';
        }
        // A stranger who sent STOP and writes again has changed their mind ("just message us here"): replies resume.
        if ($this->paused($number)) {
            return '';
        }
        $first = !$c && !$db->col("SELECT 1 FROM whatsapp_inbox WHERE from_number = ? AND kind IN ('text', 'button') AND (? IS NULL OR id < ?) LIMIT 1", [$number, $inboxId, $inboxId])
            && !$db->col('SELECT 1 FROM wa_auto_replies WHERE from_number = ? LIMIT 1', [$number]);
        if ($key === 'WELCOME' && $c) {
            return ''; // candidates don't get the welcome (his choice)
        }
        if ($first && $key !== 'WELCOME' && $key !== 'REMOVE') {
            // A stranger's first message always gets the welcome (approved: "first message from anyone"); a keyword
            // in it gets its own reply as well, except JOBS, which the welcome already answers with the jobs page.
            $sentWelcome = $this->send($number, null, 'WELCOME', $body, $inboxId);
            if ($key === null || $key === 'JOBS' || $sentWelcome === '') {
                return $sentWelcome;
            }
        }
        if ($key === null) {
            if ($c) {
                return ''; // left to Claude's answers, or to him
            }
            if ($first) {
                $key = 'WELCOME';
            } elseif (!self::officeOpen($this->now()) && !$this->anyToday($number)) {
                $key = 'CLOSED';
            } else {
                return '';
            }
        }
        if ($this->sentToday($number, $key) || $this->countToday($number) >= self::MAX_PER_DAY) {
            return '';
        }
        return $this->send($number, $c, $key, $body, $inboxId);
    }

    private function sentToday(string $number, string $key): bool
    {
        return (bool) $this->app->db->col("SELECT 1 FROM wa_auto_replies WHERE from_number = ? AND keyword = ? AND status = 'sent' AND created_at > ? LIMIT 1",
            [$number, mb_substr($key, 0, 20), $this->since(24)]);
    }

    private function anyToday(string $number): bool
    {
        return $this->countToday($number) > 0;
    }

    private function countToday(string $number): int
    {
        return (int) $this->app->db->col("SELECT COUNT(*) FROM wa_auto_replies WHERE from_number = ? AND status = 'sent' AND created_at > ?", [$number, $this->since(24)]);
    }

    private function send(string $number, ?array $c, string $key, string $body, ?int $inboxId): string
    {
        $db = $this->app->db;
        $text = self::text($key);
        if ($text === '' || (!self::$sender && !(new WaBridge($this->app))->live())) {
            return ''; // sending switched off in Settings: nothing goes, nothing to log
        }
        $to = WhatsApp::number(['phone' => '+91' . $number, 'phone_norm' => null]);
        $err = $to ? (self::$sender ? (self::$sender)($to, $text) : (new WaBridge($this->app))->sendText($to, $text)) : 'no number WhatsApp can use';
        $replyId = null;
        if ($err === null && $c) {
            // Into their conversation, as from Recruit; their message counts as answered (Claude's answers leave it),
            // except TEAM, which waits for a person.
            $owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
            $replyId = $db->insert('candidate_messages', ['candidate_id' => (int) $c['id'], 'direction' => 'out', 'source' => 'whatsapp', 'body' => mb_substr($text, 0, 5000),
                'received_at' => date('Y-m-d H:i:s'), 'read_at' => date('Y-m-d H:i:s'), 'sent_by' => $owner ?: null]);
            if ($key !== 'TEAM' && !in_array($key, self::CLIENT, true)) {
                $db->run("UPDATE candidate_messages SET read_at = COALESCE(read_at, NOW()) WHERE candidate_id = ? AND direction = 'in' AND source = 'whatsapp' AND read_at IS NULL", [$c['id']]);
            }
        }
        $db->insert('wa_auto_replies', ['from_number' => $number, 'candidate_id' => $c ? (int) $c['id'] : null, 'inbox_id' => $inboxId, 'keyword' => mb_substr($key, 0, 20),
            'status' => $err === null ? 'sent' : 'failed', 'error' => $err !== null ? mb_substr($err, 0, 300) : null, 'their_text' => mb_substr(trim($body), 0, 500),
            'reply_message_id' => $replyId, 'created_at' => date('Y-m-d H:i:s', $this->now())]);
        if ($inboxId && $err === null) {
            $db->run("UPDATE whatsapp_inbox SET handled = COALESCE(handled, ?) WHERE id = ?", ['auto_' . strtolower(mb_substr($key, 0, 14)), $inboxId]);
        }
        $c && Audit::log('wa_auto_reply', 'candidate', (int) $c['id'], ['keyword' => $key, 'sent' => $err === null]);
        return $err === null ? $key : '';
    }

    /** The name shown for a keyword (Reports, My day, the chat). */
    public static function label(string $key): string
    {
        return match (true) {
            $key === 'WELCOME' => 'Welcome message',
            $key === 'CLOSED' => 'Office closed note',
            str_starts_with($key, 'BUTTON:') => 'Button reply',
            $key === 'CLAUDE' => "Claude's answer",
            default => $key,
        };
    }

    /** My day: prospective clients who wrote a client word in the last week (from numbers not in Recruit, or anyone). */
    public function clientEnquiries(int $days = 7): array
    {
        return $this->app->db->all("SELECT from_number, keyword, their_text, MAX(created_at) AS at FROM wa_auto_replies
            WHERE keyword IN ('" . implode("','", self::CLIENT) . "') AND created_at > NOW() - INTERVAL " . max(1, $days) . " DAY
            GROUP BY from_number, keyword, their_text ORDER BY at DESC LIMIT 20");
    }

    /** Reports: what went, newest first. */
    public function recent(int $limit = 50): array
    {
        return $this->app->db->all('SELECT w.*, c.full_name FROM wa_auto_replies w LEFT JOIN candidates c ON c.id = w.candidate_id ORDER BY w.id DESC LIMIT ' . (int) $limit);
    }
}
