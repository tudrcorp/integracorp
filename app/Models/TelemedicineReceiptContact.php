<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Persona guardada por un médico para enviarle el link del comprobante de entrega.
 */
class TelemedicineReceiptContact extends Model
{
    protected $table = 'telemedicine_receipt_contacts';

    protected $fillable = [
        'user_id',
        'name',
        'phone',
        'email',
        'use_count',
        'last_used_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'use_count' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        $contact = array_filter([
            filled($this->phone) ? '+'.$this->phone : null,
            $this->email,
        ]);

        return trim(($this->name ?: 'Sin nombre').($contact !== [] ? ' · '.implode(' · ', $contact) : ''));
    }
}
