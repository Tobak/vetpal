<?php

// Italian messages for the Laravel validation rules the API uses (signing in and up, the profile, uploads).
// Rules not listed here fall back to English.
return [
    'array' => 'Il campo :attribute deve essere un elenco.',
    'confirmed' => 'La conferma del campo :attribute non corrisponde.',
    'current_password' => 'La password non è corretta.',
    'email' => 'Il campo :attribute deve essere un indirizzo email valido.',
    'file' => 'Il campo :attribute deve essere un file.',
    'max' => [
        'array' => 'Il campo :attribute non può avere più di :max elementi.',
        'file' => 'Il file :attribute non può superare i :max KB.',
        'string' => 'Il campo :attribute non può superare i :max caratteri.',
    ],
    'min' => [
        'string' => 'Il campo :attribute deve avere almeno :min caratteri.',
    ],
    'required' => 'Il campo :attribute è obbligatorio.',
    'string' => 'Il campo :attribute deve essere un testo.',
    'unique' => 'Il campo :attribute è già in uso.',

    'attributes' => [
        'name' => 'nome',
        'current_password' => 'password attuale',
        'email' => 'email',
        'password' => 'password',
        'files' => 'file',
    ],
];
