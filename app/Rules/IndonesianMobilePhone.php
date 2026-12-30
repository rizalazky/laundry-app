<?php

namespace App\Rules;

use App\Models\Customer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Customer phone numbers are mandatory: invoices and ready-for-pickup
 * notices are sent to the customer over WhatsApp, so the number must be
 * a valid Indonesian mobile number (08..., 62..., or +62...).
 */
class IndonesianMobilePhone implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! Customer::isValidPhone(is_string($value) ? $value : null)) {
            $fail('Nomor HP / WhatsApp wajib diisi dengan nomor seluler Indonesia yang valid (contoh: 081234567890).');
        }
    }
}
