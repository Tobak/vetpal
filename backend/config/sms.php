<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The SMS provider
    |--------------------------------------------------------------------------
    |
    | greeksms.gr's HTTP interface (httpgreeksms.pdf): one POST per message to
    | SMS_URL with the account's username and password, the sender field and
    | the text, answering either «<id> UR:<username>» or «Error:<number>».
    | App\Services\SmsGateway is the only place that speaks it.
    |
    | Without a username and a password there is no provider: the message is
    | counted against what the clinic has bought and the row is marked, and
    | nothing leaves the machine — which is what VetPal did before a provider
    | was connected at all, and what it still does in the tests (no test of
    | ours touches the network).
    |
    */

    'url' => env('SMS_URL', 'https://sms1.greeksms.gr/'),

    'username' => env('SMS_USERNAME'),

    'password' => env('SMS_PASSWORD'),

    /*
    |--------------------------------------------------------------------------
    | Who it comes from
    |--------------------------------------------------------------------------
    |
    | One sender field for the whole of VetPal, not one per clinic: a provider
    | sells the alphanumeric senders it will carry, and a name made up out of
    | a clinic's own would be one it has never registered. The clinic's name
    | is the first thing the text itself says instead (App\Support\SmsText),
    | so an owner still reads who is writing to them.
    |
    | 'type' is the provider's sender_type: 5 alphanumeric (at most 11
    | characters, no space), 1 a national number, 0 an international one (at
    | most 16 digits).
    |
    */

    'sender' => [
        'id' => env('SMS_SENDER', 'VetPal'),
        'type' => env('SMS_SENDER_TYPE', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | While This Is Being Developed
    |--------------------------------------------------------------------------
    |
    | SMS_TO_NUMBER is the SMS half of MAIL_TO_ADDRESS (config/mail.php): while
    | it is set, every message of the whole application goes to that one
    | mobile instead of the owner's, with «[the owner's number] » in front of
    | the text so a phone full of them can still be told apart. Both
    | disappear the moment the setting is cleared.
    |
    | An SMS is not an email: it costs the clinic one of the messages it has
    | bought and it reaches a stranger's pocket, so this matters more here than
    | it does there. Leave it empty only when the owners really are to be
    | written to.
    |
    */

    'to' => [
        'number' => env('SMS_TO_NUMBER'),
    ],

    /*
    |--------------------------------------------------------------------------
    | The wire
    |--------------------------------------------------------------------------
    |
    | 'charset' is what the text is encoded as on its way out, and it is
    | **UTF-8** although the provider's own manual asks for iso-8859-7: that
    | manual is from 2010, and the interface it describes has moved on. A
    | Greek message sent in iso-8859-7 is refused outright today — «Error:10»,
    | which its own table calls a bad recipient number — while the same
    | message in UTF-8 is taken (measured both ways against the live
    | interface, 2026-11-08, with the same recipient and the same everything
    | else). It stays a setting all the same: it is the one thing about that
    | interface nothing in an answer can tell us, so a provider that changes
    | its mind again is one line here rather than Greek arriving as rubbish
    | with nothing to say why.
    |
    | 'timeout' is seconds. A clinic is standing in front of the screen
    | waiting for the message to go, so it is short: a provider that has not
    | answered in that long is reported as a refusal and the message is not
    | marked as sent.
    |
    */

    'charset' => env('SMS_CHARSET', 'UTF-8'),

    'timeout' => (int) env('SMS_TIMEOUT', 15),

];
