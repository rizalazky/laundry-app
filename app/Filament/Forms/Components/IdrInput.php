<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\TextInput;
use Filament\Support\RawJs;

class IdrInput extends TextInput
{
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->inputMode('decimal')
            ->mask(RawJs::make(<<<'JS'
                $money($input, ',', '.', 2)
            JS))
            ->mutateStateForValidationUsing(fn (mixed $state): mixed => $this->normalizeLocalizedValue($state))
            ->dehydrateStateUsing(fn (mixed $state): mixed => $this->normalizeLocalizedValue($state))
            ->formatStateUsing(fn (mixed $state): mixed => $this->formatLocalizedState($state));
    }

    private function normalizeLocalizedValue(mixed $state): mixed
    {
        if (! is_string($state)) {
            return $state;
        }

        $value = trim($state);

        if (str_contains($value, ',')) {
            return str_replace(',', '.', str_replace('.', '', $value));
        }

        if (preg_match('/^-?\d{1,3}(?:\.\d{3})+$/', $value) === 1) {
            return str_replace('.', '', $value);
        }

        return $value;
    }

    private function formatLocalizedState(mixed $state): mixed
    {
        // Callers may prefill an already thousand-separated value
        // (e.g. "5.000" from MoneyFormatter). Normalize first so it is
        // not re-read as the float 5.0 and displayed as just "5"
        // (UAT-042/UAT-083).
        $state = $this->normalizeLocalizedValue($state);

        if ($state === null || $state === '' || ! is_numeric($state)) {
            return $state;
        }

        $value = (float) $state;

        return abs($value - round($value)) < 0.0000001
            ? number_format($value, 0, ',', '.')
            : number_format($value, 2, ',', '.');
    }
}
