<?php

namespace App\Rules;

use App\Models\Customer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class UniqueCustomerPhone implements ValidationRule
{
    public function __construct(
        private readonly int $tenantId,
        private readonly ?int $ignoreCustomerId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (blank($value)) {
            return;
        }

        $normalizedPhone = Customer::normalizePhone((string) $value);

        if ($normalizedPhone !== null && Customer::query()
            ->where('tenant_id', $this->tenantId)
            ->where('phone_unique', $normalizedPhone)
            ->when($this->ignoreCustomerId !== null, fn ($query) => $query->whereKeyNot($this->ignoreCustomerId))
            ->exists()) {
            $fail('Nomor telepon / WhatsApp sudah digunakan oleh pelanggan lain.');
        }
    }
}
