<?php

// Greek messages for the Laravel validation rules the API uses (signing in and up, the profile, uploads).
// Rules not listed here fall back to English.
return [
    'array' => 'Το πεδίο :attribute πρέπει να είναι λίστα.',
    'confirmed' => 'Η επιβεβαίωση του πεδίου :attribute δεν ταιριάζει.',
    'current_password' => 'Ο κωδικός δεν είναι σωστός.',
    'email' => 'Το πεδίο :attribute πρέπει να είναι έγκυρο email.',
    'file' => 'Το πεδίο :attribute πρέπει να είναι αρχείο.',
    'max' => [
        'array' => 'Το πεδίο :attribute δεν μπορεί να έχει περισσότερα από :max στοιχεία.',
        'file' => 'Το αρχείο :attribute δεν μπορεί να είναι μεγαλύτερο από :max KB.',
        'string' => 'Το πεδίο :attribute δεν μπορεί να έχει περισσότερους από :max χαρακτήρες.',
    ],
    'min' => [
        'string' => 'Το πεδίο :attribute πρέπει να έχει τουλάχιστον :min χαρακτήρες.',
    ],
    'password' => [
        'letters' => 'Ο :attribute πρέπει να περιέχει τουλάχιστον ένα γράμμα.',
        'mixed' => 'Ο :attribute πρέπει να περιέχει κεφαλαίο και μικρό γράμμα.',
        'numbers' => 'Ο :attribute πρέπει να περιέχει τουλάχιστον έναν αριθμό.',
        'symbols' => 'Ο :attribute πρέπει να περιέχει τουλάχιστον ένα σύμβολο.',
        'uncompromised' => 'Αυτός ο :attribute έχει εμφανιστεί σε διαρροή δεδομένων. Διαλέξτε άλλον.',
    ],
    'required' => 'Το πεδίο :attribute είναι υποχρεωτικό.',
    'string' => 'Το πεδίο :attribute πρέπει να είναι κείμενο.',
    'unique' => 'Το :attribute χρησιμοποιείται ήδη.',

    'attributes' => [
        'name' => 'όνομα',
        'nickname' => 'μικρό όνομα',
        'clinic_name' => 'όνομα ιατρείου',
        'current_password' => 'τρέχων κωδικός',
        'email' => 'email',
        'password' => 'κωδικός',
        'files' => 'αρχεία',
    ],
];
