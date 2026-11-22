<?php

/*
 * Trusted reverse proxies, read by Laravel's TrustProxies middleware.
 *
 * Leave TRUSTED_PROXIES empty (the default) when the application is served
 * directly, as on Laragon or Hostinger without a CDN: then X-Forwarded-* headers
 * are ignored and the client IP used for rate limits cannot be forged.
 *
 * Behind a proxy or CDN (for example Hostinger CDN or Cloudflare), set it to the
 * proxy's own addresses, comma separated. Never use "*" on a public network: any
 * client could then forge X-Forwarded-For and escape the per-IP rate limits.
 * See docs/SECURITY.md.
 */
return [
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
