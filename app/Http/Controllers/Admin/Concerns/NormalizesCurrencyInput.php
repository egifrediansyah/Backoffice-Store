<?php

namespace App\Http\Controllers\Admin\Concerns;

use Illuminate\Http\Request;

trait NormalizesCurrencyInput
{
    /**
     * Strip Rupiah currency formatting (dots, spaces, "Rp") before integer validation.
     *
     * @param  array<int, string>  $fields
     */
    protected function normalizeCurrencyFields(Request $request, array $fields): void
    {
        $normalized = [];

        foreach ($fields as $field) {
            if ($request->has($field)) {
                $digits = preg_replace('/\D/', '', (string) $request->input($field));
                $normalized[$field] = $digits === '' ? null : (int) $digits;
            }
        }

        if ($normalized !== []) {
            $request->merge($normalized);
        }
    }
}
