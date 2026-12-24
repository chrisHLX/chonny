<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A problem the desktop app logged, a crash, or its daily check-in (the app_reports migration,
 * Api\CoachReportController, and the "Desktop app" part of ops:daily-report).
 */
class AppReport extends Model
{
    public const KINDS = ['error', 'crash', 'checkin'];

    /** Rows older than this are removed by the daily check. */
    public const KEEP_DAYS = 90;

    protected $fillable = ['user_id', 'kind', 'message', 'count', 'app_version', 'os', 'first_at', 'last_at', 'data'];

    protected function casts(): array
    {
        return [
            'first_at' => 'datetime',
            'last_at' => 'datetime',
            'data' => 'array',
            'count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * What a report may hold, whatever the app sent: no Windows user name in a path, no email
     * address, no key or token. The app hides these too (Reporter.Scrub); this is the second pass.
     */
    public static function scrub(string $text): string
    {
        $text = preg_replace('~([A-Za-z]:[\\\\/](?:Users|Documents and Settings)[\\\\/])[^\\\\/:*?"<>|\r\n]+~i', '$1…', $text);
        $text = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $text);
        $text = preg_replace('/([?&](?:key|api_key|token|access_token)=)[^&\s"]+/i', '$1[hidden]', $text);
        $text = preg_replace('/\b(Bearer\s+)\S+/i', '$1[hidden]', $text);
        $text = preg_replace('/\b[A-Za-z0-9_-]{40,}\b/', '[hidden]', $text);

        return mb_substr(trim($text), 0, 1000);
    }
}
