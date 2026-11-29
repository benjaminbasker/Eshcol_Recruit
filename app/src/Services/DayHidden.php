<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * My day sections put away with their "x" (Benjamin, 29 Nov 2026: "My day is cluttered"). Per person, kept on the
 * server (any browser, any device). A section stays away for the rest of that day, and comes back the next day, or
 * sooner when it holds more than it did when he put it away (something new arrived). "Show them" brings them all
 * back. Only what My day shows changes: no candidate, message or task is touched.
 */
final class DayHidden
{
    /** The sections that can be put away, with the name My day shows for each. */
    public const SECTIONS = [
        'client-decisions' => 'Client decisions', 'interviews' => 'Interviews', 'messages' => 'Messages',
        'applications-to-review' => 'Applications to review', 'shortlists-to-send' => 'Shortlists to send',
        'contact-changes-to-approve' => 'Contact changes to approve', 'no-longer-interested' => 'No longer interested',
        'other' => 'Other', 'notes' => 'Also worth a look', 'upcoming' => 'Interviews coming up',
        'responses' => 'Responses', 'open-roles' => 'Open positions',
    ];

    public function __construct(private App $app)
    {
    }

    /** The section key for a to-do group name ("Contact changes to approve" → contact-changes-to-approve). */
    public static function key(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }

    private function ready(): bool
    {
        return !in_array('085_day_hidden', (new Migrator($this->app))->pending(), true);
    }

    /** Put a section away for today, remembering how many things it held. False for an unknown section. */
    public function hide(int $userId, string $section, int $count): bool
    {
        if (!isset(self::SECTIONS[$section]) || $userId <= 0 || !$this->ready()) {
            return false;
        }
        $count = max(0, min($count, 1000000));
        $this->app->db->run('INSERT INTO day_hidden (user_id, section, hidden_on, count_at, hidden_at) VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE hidden_on = VALUES(hidden_on), count_at = VALUES(count_at), hidden_at = NOW()', [$userId, $section, date('Y-m-d'), $count]);
        return true;
    }

    /** Bring every section back (today's and any older rows). */
    public function showAll(int $userId): void
    {
        if ($this->ready()) {
            $this->app->db->run('DELETE FROM day_hidden WHERE user_id = ?', [$userId]);
        }
    }

    /**
     * Which of today's sections stay away, given how many things each holds now.
     * @param array<string,int> $counts section key => what it holds now
     * @return list<string> the keys to leave off the page
     */
    public function hidden(int $userId, array $counts): array
    {
        if ($userId <= 0 || !$this->ready()) {
            return [];
        }
        $out = [];
        foreach ($this->app->db->all('SELECT section, count_at FROM day_hidden WHERE user_id = ? AND hidden_on = ?', [$userId, date('Y-m-d')]) as $r) {
            $now = $counts[$r['section']] ?? null;
            if ($now !== null && $now <= (int) $r['count_at']) {
                $out[] = $r['section'];
            }
        }
        return $out;
    }

    /** Old rows (before today) do nothing; the nightly clean-up may drop them. */
    public function prune(): int
    {
        return $this->ready() ? $this->app->db->run('DELETE FROM day_hidden WHERE hidden_on < ?', [date('Y-m-d')])->rowCount() : 0;
    }
}
