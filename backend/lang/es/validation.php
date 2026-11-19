<?php

// Spanish messages for the Laravel validation rules the API uses (signing in and up, the profile, uploads).
// Rules not listed here fall back to English.
return [
    'array' => 'El campo :attribute debe ser una lista.',
    'confirmed' => 'La confirmación del campo :attribute no coincide.',
    'current_password' => 'La contraseña no es correcta.',
    'email' => 'El campo :attribute debe ser un email válido.',
    'file' => 'El campo :attribute debe ser un archivo.',
    'max' => [
        'array' => 'El campo :attribute no puede tener más de :max elementos.',
        'file' => 'El archivo :attribute no puede superar los :max KB.',
        'string' => 'El campo :attribute no puede tener más de :max caracteres.',
    ],
    'min' => [
        'string' => 'El campo :attribute debe tener al menos :min caracteres.',
    ],
    'password' => [
        'letters' => 'La :attribute debe contener al menos una letra.',
        'mixed' => 'La :attribute debe contener una mayúscula y una minúscula.',
        'numbers' => 'La :attribute debe contener al menos un número.',
        'symbols' => 'La :attribute debe contener al menos un símbolo.',
        'uncompromised' => 'Esta :attribute ha aparecido en una filtración de datos. Elija otra.',
    ],
    'required' => 'El campo :attribute es obligatorio.',
    'string' => 'El campo :attribute debe ser texto.',
    'unique' => 'El :attribute ya está en uso.',

    'attributes' => [
        'name' => 'nombre',
        'nickname' => 'nombre de pila',
        'clinic_name' => 'nombre de la clínica',
        'current_password' => 'contraseña actual',
        'email' => 'email',
        'password' => 'contraseña',
        'files' => 'archivos',
    ],
];
