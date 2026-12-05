<?php

namespace App\Services;

use App\Models\PbbTaxObject;
use App\Support\PbbNop;

class PbbTaxObjectLookup
{
    public function find(string $nop, ?int $taxYear = null): ?PbbTaxObject
    {
        $cleanNop = trim($nop);
        if ($cleanNop === '') {
            return null;
        }

        $normalized = PbbNop::normalize($cleanNop);
        $baseQuery = PbbTaxObject::query()
            ->when($taxYear !== null, fn ($query) => $query->where('tax_year', $taxYear));

        $match = (clone $baseQuery)
            ->where(function ($query) use ($cleanNop, $normalized): void {
                $query->where('nop', $cleanNop);
                if ($normalized !== '') {
                    $query->orWhere('nop_normalized', $normalized);
                }
            })
            ->orderByDesc('tax_year')
            ->orderBy('id')
            ->lazy(200)
            ->first(fn (PbbTaxObject $object) => $object->nop === $cleanNop
                || ($normalized !== '' && PbbNop::normalize($object->nop) === $normalized));

        if ($normalized === '') {
            return $match;
        }

        // Compatibility for old manual writes missing the derived value. A
        // newer legacy year must not be hidden by an older indexed match.
        $legacy = (clone $baseQuery)
            ->where(fn ($query) => $query->whereNull('nop_normalized')->orWhere('nop_normalized', ''))
            ->when($match !== null, fn ($query) => $query->where('tax_year', '>', $match->tax_year))
            ->orderByDesc('tax_year')
            ->orderBy('id')
            ->lazy(200)
            ->first(fn (PbbTaxObject $object) => PbbNop::normalize($object->nop) === $normalized);

        return $legacy ?? $match;
    }
}
