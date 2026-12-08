<?php

namespace App\Leads;

use App\Enums\LeadStatus;
use App\Models\Department;
use App\Models\Lead;
use App\Models\VesselCall;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The team's two contact sheets, as a CSV file or as rows copied from the spreadsheet:
 * Main Contacts ("ETA, Vessel, IMO number, IMO number, Role, Company, Address, ..., Email, Phone, Country"),
 * one row per role of a vessel, shown on the Vessels tab; and Dept Wise Contact ("Company, Vessel, ETA,
 * Port, Phone, Country, Department All, Department, Contact, Email, ..."), shown on the Companies tab.
 * read() only looks (the preview); save() stores what read() kept.
 *
 * Rows with the same vessel and ETA are one arrival. A cell with several emails is several
 * contacts. "Dept not found" or an empty department is General; several departments in one
 * cell (separated by ";" or a line break, because names contain commas) get one sequence each.
 */
class VesselSheet
{
    public const MAX_ROWS = 2000;

    /** Header as typed in the sheet (lowercased, without a trailing colon) => our field. */
    private const COLUMNS = [
        'eta' => 'eta', 'vessel' => 'vessel', 'company' => 'company', 'phone' => 'phone', 'country' => 'country',
        'department all' => 'label', 'department' => 'department', 'contact' => 'name', 'email' => 'email',
        'lisitng date' => 'listed_on', 'listing date' => 'listed_on', 'lisitng note' => 'note', 'listing note' => 'note',
        'pramary department' => 'label2', 'primary department' => 'label2',
        'company imo' => 'company_imo', 'address' => 'address', 'website' => 'website', 'web site' => 'website',
        // Main Contacts: the first "IMO number" is the ship's, the second the company's.
        'role' => 'role', 'contact person' => 'name', 'imo number' => 'ship_imo', 'date of effect' => 'in_effect',
    ];

    /** Values the team writes in a cell they could not fill. */
    private const NOTHING = ['nothing found', 'not found', 'unknown', '#error!', 'n/a', '-'];

    public function __construct(private CreateVesselCall $create) {}

    /**
     * @return array{calls: list<array>, skipped: list<string>, warnings: list<string>, error: ?string, contacts: int, phoneOnly: int,
     *               departments: array<string, int>, newDepartments: list<string>}
     */
    public function read(string $text, ?string $list = null): array
    {
        $result = ['calls' => [], 'skipped' => [], 'warnings' => [], 'error' => null, 'contacts' => 0, 'phoneOnly' => 0, 'departments' => [], 'newDepartments' => [], 'list' => 'main'];
        $rows = self::rows($text);
        $header = array_map(fn ($h) => self::COLUMNS[rtrim(mb_strtolower(trim((string) $h)), ': ')] ?? null, array_shift($rows) ?? []);
        if (count($imo = array_keys($header, 'ship_imo', true)) > 1) {
            $header[$imo[1]] = 'company_imo';
        }
        // Main Contacts has roles (or ship IMO numbers, or "Date of effect"); the Dept Wise sheet has none. The person may choose.
        $result['list'] = in_array($list, ['main', 'dept'], true) ? $list
            : (array_intersect(['role', 'ship_imo', 'in_effect'], $header) !== [] ? 'main' : 'dept');
        foreach (['eta' => 'ETA', 'vessel' => 'Vessel', 'email' => 'Email'] as $field => $title) {
            if (! in_array($field, $header, true)) {
                return ['error' => "The first row must be the column titles, and the \"{$title}\" column is missing."] + $result;
            }
        }
        if (count($rows) > self::MAX_ROWS) {
            return ['error' => 'At most '.self::MAX_ROWS.' rows at a time. This sheet has '.count($rows).'.'] + $result;
        }

        $known = Department::pluck('name')->mapWithKeys(fn ($name) => [mb_strtolower($name) => $name])->all();
        $own = CreateLead::ownAddresses();
        $blocked = collect(CreateLead::blockedAddresses())->mapWithKeys(fn ($email) => [$email => LeadStatus::Bounced->value]) // deleted bounced leads
            ->merge(Lead::toBase()->whereIn('status', [LeadStatus::Bounced->value, LeadStatus::Unsubscribed->value])->whereNotNull('email')->orderBy('status')->pluck('status', 'email'));
        // A slash date is day/month unless a row of this sheet shows month first (12/15/2026); asked about when no row tells.
        $slash = collect($rows)->map(fn ($cells) => preg_match('#^\s*(\d{1,2})/(\d{1,2})/#', (string) ($cells[array_search('eta', $header, true)] ?? ''), $m) ? [(int) $m[1], (int) $m[2]] : null)->filter();
        $dayFirst = $slash->contains(fn ($d) => $d[0] > 12) || ! $slash->contains(fn ($d) => $d[1] > 12);
        if ($slash->isNotEmpty() && ! $slash->contains(fn ($d) => max($d) > 12)) {
            $result['warnings'][] = 'Dates like '.implode('/', $slash->first()).' were read as day/month. If the sheet writes the month first, change those ETAs to a form like 2026-12-15 14:00 and upload again.';
        }
        $calls = [];
        foreach ($rows as $i => $cells) {
            $n = $i + 2; // the row number the person sees in the spreadsheet
            $row = ['eta' => '', 'vessel' => '', 'company' => '', 'phone' => '', 'country' => '', 'label' => '', 'label2' => '', 'department' => '', 'name' => '', 'email' => '', 'listed_on' => '', 'note' => '', 'company_imo' => '', 'address' => '', 'website' => '', 'role' => '', 'ship_imo' => '', 'in_effect' => ''];
            foreach ($header as $c => $field) {
                if ($field !== null && isset($cells[$c])) {
                    $value = trim((string) $cells[$c]);
                    $row[$field] = in_array(mb_strtolower($value), self::NOTHING, true) ? '' : $value;
                }
            }
            if (mb_strtolower($row['role']) === 'wrong vessel' || mb_strtolower($row['company_imo']) === 'wrong vessel') {
                $result['skipped'][] = "Row {$n}: marked \"Wrong vessel\".";

                continue;
            }
            if (implode('', $row) === '') {
                continue;
            }
            $line = fn (string $v, int $max) => mb_substr(trim(preg_replace('/\s+/', ' ', $v)), 0, $max);
            $vessel = $line($row['vessel'], 150);
            try {
                $day = preg_replace_callback('#^(\d{1,2})/(\d{1,2})/(\d{2}|\d{4})(?!\d)#',
                    fn ($m) => sprintf('%04d-%02d-%02d', strlen($m[3]) === 2 ? 2000 + (int) $m[3] : $m[3], $dayFirst ? $m[2] : $m[1], $dayFirst ? $m[1] : $m[2]),
                    preg_replace('/\s+/', ' ', $row['eta']));
                $eta = $day === '' ? null : Carbon::parse($day);
            } catch (Throwable) {
                $eta = null;
            }
            if ($vessel === '' || $eta === null) {
                $result['skipped'][] = "Row {$n}: ".($vessel === '' ? 'no vessel name.' : "the ETA \"{$row['eta']}\" is not a date (write it like 2026-12-07 14:00).");

                continue;
            }
            if ($eta->lt(today())) {
                $result['skipped'][] = "Row {$n}: {$vessel}, the ETA ({$eta->format('j M Y')}) has already passed.";

                continue;
            }

            $emails = [];
            foreach (array_filter(preg_split('/[\s,;]+/', mb_strtolower($row['email']))) as $email) {
                if (Validator::make(['e' => $email], ['e' => 'email:rfc,filter|max:255'])->fails()) {
                    $result['skipped'][] = "Row {$n}: \"{$email}\" is not an email address.";
                } elseif (in_array($email, $own, true)) {
                    $result['skipped'][] = "Row {$n}: {$email} is our own mailbox.";
                } elseif ($blocked->has($email)) {
                    $result['skipped'][] = "Row {$n}: {$email} ".($blocked[$email] === LeadStatus::Bounced->value ? 'bounced earlier (the address does not work).' : 'unsubscribed earlier.');
                } else {
                    $emails[] = $email;
                }
            }
            $phone = mb_substr($row['phone'], 0, 1000);
            // Each row's own company (a vessel's manager, owner and ISM manager differ); a bad website is left out, not an error.
            $website = Lead::website($line($row['website'], 255));
            $details = ['company' => $line($row['company'], 150) ?: null, 'company_imo' => mb_substr(preg_replace('/\D/', '', $row['company_imo']), 0, 20) ?: null,
                'address' => $line($row['address'], 500) ?: null, 'website' => Str::isUrl((string) $website, ['http', 'https']) ? $website : null,
                'country' => preg_match("/^\p{L}[\p{L} .'()-]*$/u", $row['country']) ? $line($row['country'], 100) : null, 'dept_wise' => $result['list'] === 'dept'];
            if ($emails === [] && $phone === '') {
                $result['skipped'][] = "Row {$n}: {$vessel}, no usable email and no phone number.";

                continue;
            }

            $departments = [];
            foreach (preg_split('/[;\r\n]+/', $row['department'] ?: $row['role']) as $name) {
                $name = $line($name, 60);
                $departments[] = $name === '' || mb_strtolower($name) === 'dept not found' ? null : ($known[mb_strtolower($name)] ?? $name);
            }
            $key = VesselCall::key($vessel).'|'.$eta->toDateTimeString();
            $calls[$key] ??= ['vessel' => $vessel, 'eta' => $eta->toDateTimeString(), 'company' => $line($row['company'], 150) ?: null,
                'country' => $line($row['country'], 100) ?: null, 'listed_on' => $line($row['listed_on'], 50) ?: null,
                'note' => mb_substr($row['note'], 0, 2000) ?: null, 'contacts' => []];
            foreach (array_unique($departments, SORT_REGULAR) as $department) {
                foreach ($emails ?: [null] as $email) {
                    $id = ($email ?? 'tel:'.$phone).'|'.mb_strtolower((string) $department);
                    if (isset($calls[$key]['contacts'][$id])) {
                        continue; // the same address twice in one department of one arrival
                    }
                    $calls[$key]['contacts'][$id] = ['email' => $email, 'phone' => $phone ?: null, 'name' => $line($row['name'], 100) ?: null,
                        'department' => $department, 'department_label' => $line($row['label'] ?: $row['label2'], 150) ?: null] + $details;
                    $result['contacts']++;
                    $result['phoneOnly'] += $email === null ? 1 : 0;
                    $result['departments'][$department ?? 'General'] = ($result['departments'][$department ?? 'General'] ?? 0) + 1;
                    if ($department !== null && ! isset($known[mb_strtolower($department)]) && ! in_array($department, $result['newDepartments'], true)) {
                        $result['newDepartments'][] = $department;
                    }
                }
            }
        }
        foreach ($calls as $call) {
            $other = VesselCall::where('vessel_key', VesselCall::key($call['vessel']))->where('eta', '>=', today())
                ->whereDate('eta', '!=', Carbon::parse($call['eta'])->toDateString())->orderBy('eta')->first(); // a same-day ETA joins that arrival
            if ($other !== null) {
                $result['warnings'][] = "{$call['vessel']} already has an arrival with ETA {$other->eta->format('j M Y, H:i')}. Saving adds a second arrival, and its contacts get the three emails again. If only the ETA changed, cancel and use \"Change ETA\" on Leads instead.";
            }
        }
        $result['calls'] = array_map(fn ($call) => ['contacts' => array_values($call['contacts'])] + $call, array_values($calls));
        ksort($result['departments']);

        return $result;
    }

    /**
     * Saves what read() kept: new departments first (they use the General emails until their own are written).
     *
     * @return array{vessels: int, contacts: int, updated: int} what was added, and the contacts already there whose details changed
     *
     * @throws ValidationException
     */
    public function save(array $read): array
    {
        return DB::transaction(function () use ($read) {
            $before = Lead::count();
            $this->create->updated = 0;
            $ids = [];
            foreach ($read['calls'] as $call) {
                foreach ($call['contacts'] as $c => $contact) {
                    $name = $contact['department'];
                    if ($name !== null) {
                        $ids[$name] ??= (Department::named($name) ?? Department::create(['name' => $name]))->id;
                    }
                    $call['contacts'][$c]['department_id'] = $name === null ? null : $ids[$name];
                }
                $this->create->handle($call);
            }

            return ['vessels' => count($read['calls']), 'contacts' => Lead::count() - $before, 'updated' => $this->create->updated];
        });
    }

    /** @return list<list<?string>> the sheet's rows; tab-separated when pasted, comma-separated from a .csv file */
    private static function rows(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $separator = str_contains((string) strtok($text, "\n"), "\t") ? "\t" : ',';
        $rows = [];
        while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $rows[] = $cells === [null] ? [] : $cells; // an empty line stays, so row numbers match the spreadsheet
        }
        fclose($stream);

        return $rows;
    }
}
