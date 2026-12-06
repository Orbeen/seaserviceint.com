<?php

namespace App\Leads;

use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The paste box on the Leads page: one lead per line, "email, company, department, mailbox",
 * tab or comma separated (as Excel and Sheets paste). All lines are checked first and every
 * problem is reported with its line number; nothing is saved unless every line is good.
 */
class ImportLeads
{
    public const MAX_LINES = 1000;

    private const MAILBOXES = ['' => 'both', 'auto' => 'both', 'gmail' => 'gmail', 'office' => 'office', 'agency' => 'agency'];

    /** @var list<string> */
    private array $blocked = [];

    public function __construct(private CreateLead $create, private MailboxPicker $picker) {}

    /**
     * @return Collection<int, Lead>
     *
     * @throws ValidationException with one message per bad line under "leads"
     */
    /** $startAt: when the first emails may go (null = now); follow-ups count from when each first email really went. */
    public function handle(string $text, ?CarbonInterface $startAt = null, int $phase = 1): Collection
    {
        if (! SequenceStep::allReady(null, $phase)) {
            $this->fail([CreateLead::templatesMissing($phase)]);
        }

        $lines = array_filter(preg_split('/\r\n|\r|\n/', $text), fn ($line) => trim($line) !== '');
        $first = array_key_first($lines);
        if ($first !== null && mb_strtolower(trim(preg_split('/[\t,]/', $lines[$first])[0])) === 'email') {
            unset($lines[$first]);
        }
        if ($lines === []) {
            $this->fail(['Paste at least one lead.']);
        }
        if (count($lines) > self::MAX_LINES) {
            $this->fail(['At most '.self::MAX_LINES.' leads at a time. This paste has '.count($lines).'.']);
        }

        $connected = Mailbox::all()->filter->isConnected()->keyBy('key');
        $departments = Department::with('mailbox')->get()->keyBy(fn ($d) => mb_strtolower($d->name));
        $own = CreateLead::ownAddresses();
        $this->blocked = CreateLead::blockedAddresses(); // read once for the whole paste
        $rows = $errors = $seen = [];
        foreach ($lines as $i => $line) {
            $n = $i + 1;
            $problem = $this->check($line, $n, $connected, $departments, $own, $seen, $row);
            if ($problem !== null) {
                $errors[] = "Line {$n}: {$problem}";
            } else {
                $rows[] = $row;
            }
        }
        if ($errors !== []) {
            $this->fail($errors);
        }

        return DB::transaction(fn () => new EloquentCollection(array_map(fn ($row) => $this->create->save($row + ['phase' => $phase], $this->picker->pick($row['send_choice']), $startAt), $rows)));
    }

    /** @return string|null the problem with this line, or null with $row filled in */
    private function check(string $line, int $n, Collection $connected, Collection $departments, array $own, array &$seen, ?array &$row): ?string
    {
        $cells = array_map(self::cell(...), explode(str_contains($line, "\t") ? "\t" : ',', $line));
        while (count($cells) > 6 && end($cells) === '') {
            array_pop($cells);
        }
        if (count($cells) > 6) {
            return 'too many columns. A comma in a company name? Paste straight from the spreadsheet (it uses tabs).';
        }
        // The grid sends this order; contact and vessel came later, so they are last.
        [$email, $company, $department, $mailbox, $name, $vessel] = array_pad($cells, 6, '');
        $email = mb_strtolower($email);

        $choice = self::MAILBOXES[mb_strtolower($mailbox)] ?? null;
        if ($choice === null) {
            return "unknown mailbox '{$mailbox}' (use auto, gmail, office or agency).";
        }
        $dept = $department === '' ? null : $departments->get(mb_strtolower($department));
        if ($department !== '' && $dept === null) {
            return "no department called '{$department}'.";
        }

        // Auto follows the department's own mailbox when it has one (its emails are signed for that mailbox).
        $own_mailbox = $choice === 'both' && $dept?->mailbox_id ? $connected->firstWhere('id', $dept->mailbox_id) : null;
        if ($choice === 'both' && $dept?->mailbox_id && $own_mailbox === null) {
            return 'the '.$dept->mailbox->label()." mailbox (set for {$dept->name}) is not connected.";
        }
        $choice = $own_mailbox?->key ?? $choice;

        $data = ['email' => $email, 'company' => $company === '' ? null : $company, 'send_choice' => $choice,
            'name' => $name === '' ? null : $name, 'vessel' => $vessel === '' ? null : $vessel];
        $validator = CreateLead::validator($data, companyRequired: true, ownAddresses: $own, blocked: $this->blocked);
        if ($validator->fails()) {
            return $validator->errors()->first();
        }
        $key = $email.'|'.mb_strtolower($vessel);
        if (isset($seen[$key])) {
            return $vessel === '' ? "the same email is on line {$seen[$key]}." : "the same email and vessel are on line {$seen[$key]}.";
        }
        $seen[$key] = $n;

        if ($choice === 'both' ? $connected->isEmpty() : ! $connected->has($choice)) {
            return $choice === 'both' ? 'no mailbox is connected.' : 'the '.ucfirst($choice).' mailbox is not connected.';
        }

        $row = $data + ['department_id' => $dept?->id];

        return null;
    }

    /** Trims a cell and undoes the quoting spreadsheets add to cells with quotes in them: "Ocean ""Blue"" Line". */
    private static function cell(string $cell): string
    {
        $cell = trim($cell);

        return strlen($cell) >= 2 && $cell[0] === '"' && $cell[-1] === '"' ? trim(str_replace('""', '"', substr($cell, 1, -1))) : $cell;
    }

    private function fail(array $messages): never
    {
        throw ValidationException::withMessages(['leads' => $messages]);
    }
}
