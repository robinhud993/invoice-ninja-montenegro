<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * MontenegroFiscalExchange
 *
 * Immutable proof archive of the exact signed request and raw CIS response for
 * the fiscal log attempt that received a JIKR. The bodies are stored as binary
 * data and are never rebuilt or re-serialized for export.
 *
 * The row deliberately has no foreign key to montenegro_fiscal_logs. Operational
 * log retention must not destroy the proof archive.
 */
class MontenegroFiscalExchange extends Model
{
    protected $table = 'montenegro_fiscal_exchanges';

    protected $guarded = ['id'];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function fiscalLog(): BelongsTo
    {
        return $this->belongsTo(MontenegroFiscalLog::class, 'montenegro_fiscal_log_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    public function credit(): BelongsTo
    {
        return $this->belongsTo(Credit::class)->withTrashed();
    }
}
