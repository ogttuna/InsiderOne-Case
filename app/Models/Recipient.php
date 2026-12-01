<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A campaign recipient (seeded mock person). A channel is reachable only with both consent and an address.
 */
class Recipient extends Model
{
    protected $fillable = [
        'external_ref',
        'first_name',
        'last_name',
        'email',
        'phone',
        'city',
        'locale',
        'sms_consent',
        'email_consent',
    ];

    /**
     * @return HasMany<RecipientEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(RecipientEvent::class);
    }

    protected function casts(): array
    {
        return [
            'sms_consent' => 'boolean',
            'email_consent' => 'boolean',
        ];
    }
}
