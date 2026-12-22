<?php

function product_option_label($product_name, $sku, $show_sku = true, $brand = '')
{
    $label = trim((string)$product_name);
    $code = trim((string)$sku);
    $label = $show_sku && $code !== '' ? $label . ' [Code: ' . $code . ']' : $label;
    // Brand is the product's sub category; shown only when it has one.
    $brand = trim((string)$brand);
    return $brand !== '' ? $label . ' [Brand: ' . $brand . ']' : $label;
}
