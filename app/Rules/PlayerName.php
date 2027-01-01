<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Normalizer;

final class PlayerName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        $name = Str::lower(Normalizer::normalize($value, Normalizer::FORM_KD) ?: $value);
        $name = strtr($name, [
            'а' => 'a', 'α' => 'a', 'е' => 'e', 'ε' => 'e', 'і' => 'i', 'ι' => 'i', 'м' => 'm',
            'ν' => 'v', 'ɡ' => 'g', 'ԁ' => 'd', 'τ' => 't', 'т' => 't', 'đ' => 'd',
            '@' => 'a', '4' => 'a', '3' => 'e', '1' => 'i', '!' => 'i', '7' => 't', '0' => 'o',
        ]);
        $key = preg_replace('/[^a-z]/', '', Str::ascii($name)) ?? '';
        if (! preg_match('/[\pL\pN]/u', $value) || preg_match('/a+d+m+[il]+n+|g+a+m+e+v+[il]+e+t+|quantrivien|^quantri$|bandieuhanh|banquantri|^qtv$/', $key)) {
            $fail('Chọn tên người chơi khác. Tên này dễ bị nhầm với quản trị viên Game Việt.');
        }
    }
}
