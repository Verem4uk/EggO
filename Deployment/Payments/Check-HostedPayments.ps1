#requires -Version 7.0
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$client = [Net.Http.HttpClient]::new()
$client.Timeout = [TimeSpan]::FromSeconds(30)
try {
    $response = $client.GetAsync('https://verlema.life/EggO/api/checkout.php').GetAwaiter().GetResult()
    try {
        $body = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json
        if ([int]$response.StatusCode -ne 503 -or $body.error -cne 'checkout_not_enabled') {
            throw 'The endpoint did not return the expected disabled-sandbox state.'
        }
        Write-Output 'PASS: PHP entrypoint loads private application, libraries and configuration; Checkout is disabled.'
    } finally { $response.Dispose() }

    $response = $client.GetAsync('https://verlema.life/EggO/api/checkout-return.html').GetAwaiter().GetResult()
    try {
        $body = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
        if ([int]$response.StatusCode -ne 200 -or $body -notmatch 'Stripe sandbox') {
            throw 'The sandbox return page is unavailable.'
        }
        Write-Output 'PASS: sandbox return page is available.'
    } finally { $response.Dispose() }

    $response = $client.GetAsync('https://verlema.life/payment-services/eggo/config.php').GetAwaiter().GetResult()
    try {
        if ([int]$response.StatusCode -notin @(403, 404)) { throw 'The private configuration URL must not be public.' }
        Write-Output 'PASS: private configuration is not served by the website.'
    } finally { $response.Dispose() }
} finally { $client.Dispose() }
