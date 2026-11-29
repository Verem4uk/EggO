<?php
declare(strict_types=1);
// Server-only GA4 Measurement Protocol configuration. Never ship secrets to WebGL.
return [
    'enabled' => false,
    'measurementId' => 'G-9SFVQRPPV2',
    'apiSecret' => '',
    // Sandbox is validation-only: debug requests do not enter GA4 reports.
    'environment' => 'sandbox',
];
