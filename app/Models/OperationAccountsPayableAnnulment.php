<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Historial de anulaciones y reversiones de una cuenta por pagar. Solo se agregan filas.
 */
class OperationAccountsPayableAnnulment extends Model
{
    public const ACTION_ANNUL = 'anular';

    public const ACTION_REVERT = 'revertir';

    protected $table = 'operation_accounts_payable_annulments';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'operation_accounts_payable_id',
        'action',
        'status_before',
        'status_after',
        'reason',
        'user_id',
        'user_name',
        'ip',
    ];

    public function actionLabel(): string
    {
        return $this->action === self::ACTION_REVERT ? 'Revirtió la anulación' : 'Anuló';
    }

    /**
     * @return BelongsTo<OperationAccountsPayable, $this>
     */
    public function payable(): BelongsTo
    {
        return $this->belongsTo(OperationAccountsPayable::class, 'operation_accounts_payable_id');
    }
}
