<?php

namespace App\\Filament\\Forms\\Components;

use Filament\\Forms\\Components\\TextInput;
use Filament\\Support\\RawJs;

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
            ->stripCharacters(fn (mixed $rawState): array => $this->usesLocalizedThousandsSeparator($rawState) ? ['.'] : [])
            ->mutateStateForValidationUsing(fn (mixed $state): mixed => $this->normalizeDecimalSeparator($state))
            ->mutateDehydratedStateUsing(fn (mixed $state): mixed => $this->normalizeDecimalSeparator($state))
            ->formatStateUsing(fn (mixed $state): mixed => $this->formatLocalizedState($state));
    }

    private function usesLocalizedThousandsSeparator(mixed $state): bool
    {
        $value = trim((string) $state);

        return str_contains($value, ',')
            || preg_match('/^\\d{1,3}(?:\\.\\d{3})+$/', $value) === 1;
    }

    private function normalizeDecimalSeparator(mixed $state): mixed
    {
        return is_string($state) ? str_replace(',', '.', $state) : $state;
    }

    private function formatLocalizedState(mixed $state): mixed
    {
        if ($state === null || $state === '' || ! is_numeric($state)) {
            return $state;
        }

        $value = (float) $state;

        return abs($value - round($value)) < 0.0000001
            ? number_format($value, 0, ',', '.')
            : number_format($value, 2, ',', '.');
    }
}
