<?php
// "Two Thousand Two Hundred Fifty Taka Only" (lakh / crore, as written in Bangladesh), with paisa.
if (!function_exists('amount_in_words_bd')) {
    function amount_in_words_bd($amount)
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $two = function ($n) use ($ones, $tens) { return $n < 20 ? $ones[$n] : trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]); };
        $three = function ($n) use ($ones, $two) { $h = intdiv($n, 100); $r = $n % 100; return trim(($h ? $ones[$h] . ' Hundred' : '') . ($r ? ' ' . $two($r) : '')); };
        $amount = round(abs((float)$amount), 2);
        $taka = (int)floor($amount);
        $paisa = (int)round(($amount - $taka) * 100);
        $parts = [];
        $crore = intdiv($taka, 10000000); $taka %= 10000000;
        $lakh = intdiv($taka, 100000); $taka %= 100000;
        $thousand = intdiv($taka, 1000); $taka %= 1000;
        if ($crore) $parts[] = trim(str_replace(' Taka Only', '', amount_in_words_bd($crore))) . ' Crore';
        if ($lakh) $parts[] = $two($lakh) . ' Lakh';
        if ($thousand) $parts[] = $two($thousand) . ' Thousand';
        if ($taka) $parts[] = $three($taka);
        $words = trim(implode(' ', $parts));
        if ($words === '') $words = 'Zero';
        return $words . ' Taka' . ($paisa ? ' and ' . $two($paisa) . ' Paisa' : '') . ' Only';
    }
}
