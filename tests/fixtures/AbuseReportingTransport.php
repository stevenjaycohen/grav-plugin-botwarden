<?php
namespace Grav\Plugin\Botwarden;

/** Process-isolated cURL simulation. curl_exec never opens a connection. */
function curl_init(?string $url = null): \CurlHandle|false
{
    if (($GLOBALS['abuse_transport_mode'] ?? '') === 'initialization') return false;
    return \curl_init();
}

function curl_exec(\CurlHandle $handle): bool
{
    if (($GLOBALS['abuse_transport_mode'] ?? '') === 'programming') throw new \LogicException('Synthetic internal transport error');
    return false;
}

function curl_errno(\CurlHandle $handle): int { return 28; }
function curl_getinfo(\CurlHandle $handle, int $option): int|float { return 0; }
