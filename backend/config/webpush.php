<?php

/*
 * Telling an animal's owner on their own device (App\Services\PortalPushService).
 *
 * A browser will only accept a push from a sender it can check the signature
 * of, so there is one key pair for the whole of VetPal: the public half is
 * handed to the browser when it subscribes, the private half signs every
 * message. `php artisan vetpal:push-keys` makes a pair; it goes in .env and
 * nowhere else (SKILLS §5 — secrets are never written to files or docs), and
 * it must not change afterwards, since every subscription a browser has
 * already made is tied to the public half it was given.
 *
 * With no keys set the whole feature is simply **off**: nothing is sent,
 * /api/portal/me hands no key down, and the owner's settings page draws no
 * card at all. That is what lets a fresh checkout and the test suite run with
 * no configuration, and it is why `enabled` is read from the keys rather than
 * from a flag someone could set without them.
 */

return [

    'public_key' => env('VAPID_PUBLIC_KEY', ''),

    'private_key' => env('VAPID_PRIVATE_KEY', ''),

    /*
     * Who we are, for the push service to complain to: a mailto: or https:
     * address, required by the VAPID spec. The app's own address is the
     * sensible default.
     */
    'subject' => env('VAPID_SUBJECT', 'mailto:'.env('MAIL_FROM_ADDRESS', 'info@vetpal.net')),

    /*
     * How long the push service should hold a message for a device that is
     * offline. A day: longer than a phone is off overnight, shorter than the
     * news stays worth having — an owner has no use on Thursday for "your
     * appointment has been moved" about Wednesday.
     */
    'ttl' => 86400,

    /*
     * Where OpenSSL's own configuration is, for `vetpal:push-keys` alone.
     *
     * Making an elliptic-curve key is the one thing in VetPal that needs
     * openssl.cnf; signing with a key already made does not, so this has no
     * part in sending anything. On Linux OpenSSL finds the file by itself and
     * this stays empty. The PHP that ships with XAMPP on Windows does not —
     * `openssl_pkey_new` answers «Unable to create the key» with «no such
     * file: configuration file routines» behind it — and there the file is at
     * C:/xampp/php/extras/openssl/openssl.cnf.
     */
    'openssl_conf' => env('OPENSSL_CONF', ''),

];
