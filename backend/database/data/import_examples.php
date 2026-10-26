<?php

/*
 * Example rows for the import page's example files (ImportService::template
 * with $example): a few made-up records per table that refer to each other —
 * owners, their pets, then the pets' appointments, visits and medications —
 * so the six files import in order without an error. Greek data for the
 * Greek interface, English for the others.
 *
 * Keys are import targets (field, or "field:name" / "field:with").
 * Values: fixed choices as codes (shown as their label in the file's
 * language); dates relative to today as "{-30}" (a date) or "{+3 10:00}"
 * (a date and time).
 */

return [
    'el' => [
        'owners' => [
            ['name' => 'Ελένη Μαυρίδου', 'email' => 'eleni.mavridou@example.com', 'phone' => '6944123456', 'vat_number' => '094019245', 'address' => 'Αγίας Σοφίας 12, Θεσσαλονίκη', 'municipality' => 'Θεσσαλονίκης', 'postal_code' => '54622'],
            ['name' => 'Γιώργος Σταθόπουλος', 'phone' => '6977654321', 'address' => 'Εγνατίας 45, Θεσσαλονίκη', 'landline' => '2310222333', 'municipality' => 'Θεσσαλονίκης', 'postal_code' => '54625'],
            ['name' => 'Κατερίνα Δήμου', 'email' => 'katerina.dimou@example.com', 'phone' => '6988111222'],
        ],
        'veterinarians' => [
            ['name' => 'Άννα Κωνσταντίνου', 'specialty' => 'Παθολογία', 'email' => 'anna@example.com', 'phone' => '2310555101', 'license_number' => 'ΘΕΣ-1021', 'status' => 'active'],
            ['name' => 'Πέτρος Ιωάννου', 'specialty' => 'Χειρουργική', 'phone' => '2310555102', 'license_number' => 'ΘΕΣ-1187', 'status' => 'active'],
        ],
        'patients' => [
            ['owner_id:name' => 'Ελένη Μαυρίδου', 'name' => 'Μπόμπος', 'species_id:name' => 'Σκύλος', 'breed_id:name' => 'Λαμπραντόρ', 'sex' => 'Male', 'sterilized' => 'yes', 'date_of_birth' => '2021-04-12', 'sterilized_on' => '2022-03-15', 'color' => 'Κίτρινο', 'passport_number' => 'GR01-0012345', 'microchip' => '941000024680135', 'rabies_vaccinated_on' => '2026-03-02'],
            ['owner_id:name' => 'Γιώργος Σταθόπουλος', 'name' => 'Ζιζή', 'species_id:name' => 'Γάτα', 'breed_id:name' => 'Περσική', 'sex' => 'Female', 'sterilized' => 'yes', 'date_of_birth' => '2019-09-03', 'sterilized_on' => '2020-02-10', 'color' => 'Λευκό', 'passport_number' => 'GR01-0012346'],
            ['owner_id:name' => 'Κατερίνα Δήμου', 'name' => 'Ρόκυ', 'species_id:name' => 'Σκύλος', 'breed_id:name' => 'Ημίαιμο', 'sex' => 'Male', 'sterilized' => 'no', 'date_of_birth' => '2018-01-20', 'color' => 'Μαύρο-καφέ', 'passport_number' => 'GR01-0012347', 'rabies_vaccinated_on' => '2026-01-18'],
        ],
        'appointments' => [
            ['patient_id:name' => 'Μπόμπος', 'patient_id:with' => 'Ελένη Μαυρίδου', 'start_time' => '{+3 10:00}', 'end_time' => '{+3 10:30}', 'status' => 'scheduled', 'reason' => 'Ετήσιο εμβόλιο', 'veterinarian_id:name' => 'Άννα Κωνσταντίνου'],
            ['patient_id:name' => 'Ζιζή', 'patient_id:with' => 'Γιώργος Σταθόπουλος', 'start_time' => '{+4 12:00}', 'end_time' => '{+4 12:30}', 'status' => 'scheduled', 'reason' => 'Επανέλεγχος δέρματος', 'veterinarian_id:name' => 'Άννα Κωνσταντίνου'],
            ['patient_id:name' => 'Ρόκυ', 'patient_id:with' => 'Κατερίνα Δήμου', 'start_time' => '{+5 17:00}', 'end_time' => '{+5 18:00}', 'status' => 'scheduled', 'reason' => 'Αφαίρεση ραμμάτων', 'veterinarian_id:name' => 'Πέτρος Ιωάννου'],
        ],
        'clinical_history' => [
            ['patient_id:name' => 'Μπόμπος', 'patient_id:with' => 'Ελένη Μαυρίδου', 'visit_date' => '{-40}', 'weight_kg' => '31.40', 'complaint' => 'Ξύσιμο στα αυτιά', 'diagnosis' => 'Εξωτερική ωτίτιδα', 'treatment' => 'Καθαρισμός αυτιών, ωτικές σταγόνες για 10 ημέρες', 'notes' => 'Επανέλεγχος σε 2 εβδομάδες'],
            ['patient_id:name' => 'Ζιζή', 'patient_id:with' => 'Γιώργος Σταθόπουλος', 'visit_date' => '{-20}', 'weight_kg' => '4.25', 'complaint' => 'Τριχόπτωση', 'diagnosis' => 'Αλλεργική δερματίτιδα', 'treatment' => 'Αντιπαρασιτικό και ειδική τροφή'],
            ['patient_id:name' => 'Ρόκυ', 'patient_id:with' => 'Κατερίνα Δήμου', 'visit_date' => '{-7}', 'weight_kg' => '18.70', 'complaint' => 'Τραύμα στο πόδι', 'diagnosis' => 'Θλαστικό τραύμα', 'treatment' => 'Συρραφή, αντιβίωση', 'notes' => 'Αφαίρεση ραμμάτων σε 10-12 ημέρες'],
        ],
        'medications' => [
            ['patient_id:name' => 'Μπόμπος', 'patient_id:with' => 'Ελένη Μαυρίδου', 'drug' => 'Ωτικές σταγόνες', 'dose' => '5 σταγόνες', 'frequency' => '2 φορές την ημέρα', 'route' => 'ear', 'start_date' => '{-40}', 'end_date' => '{-30}'],
            ['patient_id:name' => 'Ρόκυ', 'patient_id:with' => 'Κατερίνα Δήμου', 'drug' => 'Αμοξικιλλίνη', 'dose' => '½ δισκίο', 'frequency' => 'Κάθε 12 ώρες', 'route' => 'oral', 'start_date' => '{-7}', 'end_date' => '{+3}', 'notes' => 'Με το φαγητό'],
        ],
    ],
    'en' => [
        'owners' => [
            ['name' => 'Helen Marsh', 'email' => 'helen.marsh@example.com', 'phone' => '447700900123', 'address' => '12 Rose Lane, Bristol', 'municipality' => 'Bristol', 'postal_code' => 'BS1 4DJ'],
            ['name' => 'George Stanton', 'phone' => '447700900456', 'address' => '45 Mill Road, Bristol', 'landline' => '441179460555', 'municipality' => 'Bristol', 'postal_code' => 'BS3 1QE'],
            ['name' => 'Kate Dimmock', 'email' => 'kate.dimmock@example.com', 'phone' => '447700900789'],
        ],
        'veterinarians' => [
            ['name' => 'Anna Constantine', 'specialty' => 'Internal medicine', 'email' => 'anna@example.com', 'phone' => '441179460101', 'license_number' => 'RCVS-1021', 'status' => 'active'],
            ['name' => 'Peter Johns', 'specialty' => 'Surgery', 'phone' => '441179460102', 'license_number' => 'RCVS-1187', 'status' => 'active'],
        ],
        'patients' => [
            ['owner_id:name' => 'Helen Marsh', 'name' => 'Bobby', 'species_id:name' => 'Dog', 'breed_id:name' => 'Labrador', 'sex' => 'Male', 'sterilized' => 'yes', 'date_of_birth' => '2021-04-12', 'sterilized_on' => '2022-03-15', 'color' => 'Yellow', 'passport_number' => 'GB52-0012345', 'microchip' => '826000024680135', 'rabies_vaccinated_on' => '2026-03-02'],
            ['owner_id:name' => 'George Stanton', 'name' => 'Ziggy', 'species_id:name' => 'Cat', 'breed_id:name' => 'Persian', 'sex' => 'Female', 'sterilized' => 'yes', 'date_of_birth' => '2019-09-03', 'sterilized_on' => '2020-02-10', 'color' => 'White', 'passport_number' => 'GB52-0012346'],
            ['owner_id:name' => 'Kate Dimmock', 'name' => 'Rocky', 'species_id:name' => 'Dog', 'breed_id:name' => 'Mixed', 'sex' => 'Male', 'sterilized' => 'no', 'date_of_birth' => '2018-01-20', 'color' => 'Black and tan', 'passport_number' => 'GB52-0012347', 'rabies_vaccinated_on' => '2026-01-18'],
        ],
        'appointments' => [
            ['patient_id:name' => 'Bobby', 'patient_id:with' => 'Helen Marsh', 'start_time' => '{+3 10:00}', 'end_time' => '{+3 10:30}', 'status' => 'scheduled', 'reason' => 'Yearly vaccination', 'veterinarian_id:name' => 'Anna Constantine'],
            ['patient_id:name' => 'Ziggy', 'patient_id:with' => 'George Stanton', 'start_time' => '{+4 12:00}', 'end_time' => '{+4 12:30}', 'status' => 'scheduled', 'reason' => 'Skin check-up', 'veterinarian_id:name' => 'Anna Constantine'],
            ['patient_id:name' => 'Rocky', 'patient_id:with' => 'Kate Dimmock', 'start_time' => '{+5 17:00}', 'end_time' => '{+5 18:00}', 'status' => 'scheduled', 'reason' => 'Stitches out', 'veterinarian_id:name' => 'Peter Johns'],
        ],
        'clinical_history' => [
            ['patient_id:name' => 'Bobby', 'patient_id:with' => 'Helen Marsh', 'visit_date' => '{-40}', 'weight_kg' => '31.40', 'complaint' => 'Scratching his ears', 'diagnosis' => 'Otitis externa', 'treatment' => 'Ear cleaning, ear drops for 10 days', 'notes' => 'Check again in 2 weeks'],
            ['patient_id:name' => 'Ziggy', 'patient_id:with' => 'George Stanton', 'visit_date' => '{-20}', 'weight_kg' => '4.25', 'complaint' => 'Hair loss', 'diagnosis' => 'Allergic dermatitis', 'treatment' => 'Flea treatment and a special diet'],
            ['patient_id:name' => 'Rocky', 'patient_id:with' => 'Kate Dimmock', 'visit_date' => '{-7}', 'weight_kg' => '18.70', 'complaint' => 'Cut paw', 'diagnosis' => 'Laceration', 'treatment' => 'Stitches, antibiotics', 'notes' => 'Stitches out in 10-12 days'],
        ],
        'medications' => [
            ['patient_id:name' => 'Bobby', 'patient_id:with' => 'Helen Marsh', 'drug' => 'Ear drops', 'dose' => '5 drops', 'frequency' => 'Twice a day', 'route' => 'ear', 'start_date' => '{-40}', 'end_date' => '{-30}'],
            ['patient_id:name' => 'Rocky', 'patient_id:with' => 'Kate Dimmock', 'drug' => 'Amoxicillin', 'dose' => '½ tablet', 'frequency' => 'Every 12 hours', 'route' => 'oral', 'start_date' => '{-7}', 'end_date' => '{+3}', 'notes' => 'With food'],
        ],
    ],
];
