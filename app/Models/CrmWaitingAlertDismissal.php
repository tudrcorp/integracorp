<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un analista decidió no ver más un caso en la modal roja «cliente sin respuesta», con su razón.
 * Vale para ese caso mientras siga abierto; el caso y lo que ven los demás no cambian.
 */
class CrmWaitingAlertDismissal extends Model
{
    protected $table = 'crm_waiting_alert_dismissals';

    protected $fillable = [
        'handoff_id',
        'user_id',
        'user_name',
        'case_kind',
        'owner_user_id',
        'reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'owner_user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
