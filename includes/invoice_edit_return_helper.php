<?php

/*
 * Edit Invoice → Update goes back to the page the invoice was opened from (Create Invoice,
 * Invoice List, Partner Ledger…). Only a page of this site is taken; otherwise the invoice view.
 */
function invoice_edit_return_path($candidate)
{
    $candidate = trim((string)$candidate);
    if ($candidate === '') return '';
    $parts = parse_url($candidate);
    if ($parts === false) return '';
    if (!empty($parts['host']) && strcasecmp($parts['host'], (string)($_SERVER['HTTP_HOST'] ?? '')) !== 0) return '';
    $path = (string)($parts['path'] ?? '');
    $root = rtrim(app_path(''), '/');
    if ($path === '' || ($root !== '' && strpos($path, $root . '/') !== 0) || $path[0] !== '/') return '';
    if (preg_match('#/(edit_invoice|update_invoice)\.php$#', $path)) return '';
    return $path . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
}
