<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One search of a keyword by the SERP Scrapper extension. */
class KeywordRun extends Model
{
    protected $guarded = ['id'];

    /** Set by withPageInfo() for the table rows. */
    public bool $isLatest = false;

    public array $siteCounts = [];

    protected function casts(): array
    {
        return [
            'control_at' => 'datetime', 'started_at' => 'datetime', 'searched_at' => 'datetime', 'ingest_report' => 'array',
        ];
    }

    public function keyword(): BelongsTo
    {
        return $this->belongsTo(Keyword::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Seconds since Search was pressed; null when the start was never recorded. */
    public function elapsed(): ?int
    {
        return $this->started_at ? max(0, now()->getTimestamp() - $this->started_at->getTimestamp()) : null;
    }

    /** Same form as the live timer on the page. */
    public static function formatDuration(?int $seconds): string
    {
        return $seconds === null ? '—' : intdiv($seconds, 60).'m '.($seconds % 60).'s';
    }

    /** Marks each keyword's newest run (only that one may be searched again) and counts its websites by status. */
    public static function withPageInfo(Collection $runs): void
    {
        $latest = self::whereIn('keyword_id', $runs->pluck('keyword_id')->unique())->groupBy('keyword_id')->selectRaw('max(id) as id')->pluck('id')->flip();
        $counts = Site::whereIn('keyword_run_id', $runs->pluck('id'))->selectRaw('keyword_run_id, status, count(*) as n')
            ->groupBy('keyword_run_id', 'status')->get()->groupBy('keyword_run_id');
        foreach ($runs as $run) {
            $run->isLatest = $latest->has($run->id);
            $run->siteCounts = $counts->get($run->id, collect())->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        }
    }
}
