<?php

/**
 * Predefined species and breeds, loaded by Database\Seeders\ReferenceDataSeeder
 * when the species table is empty. Format: [Greek name, English name, [[Greek breed, English breed], ...]].
 * The English names let CSV files written in English be matched on import.
 */
return [
    ['Σκύλος', 'Dog', [
        ['Ημίαιμο', 'Mixed'], ['Λαμπραντόρ', 'Labrador'], ['Γκόλντεν Ρετρίβερ', 'Golden Retriever'],
        ['Γερμανικός Ποιμενικός', 'German Shepherd'], ['Μπιγκλ', 'Beagle'], ['Τσιουάουα', 'Chihuahua'],
        ['Κανίς', 'Poodle'], ['Χάσκι Σιβηρίας', 'Siberian Husky'], ['Γιορκσάιρ Τεριέ', 'Yorkshire Terrier'],
        ['Γαλλικό Μπουλντόγκ', 'French Bulldog'], ['Κόκερ Σπάνιελ', 'Cocker Spaniel'], ['Ροτβάιλερ', 'Rottweiler'],
        ['Μάλτεζ', 'Maltese'], ['Μπόρντερ Κόλεϊ', 'Border Collie'], ['Ελληνικός Ποιμενικός', 'Greek Shepherd'],
        ['Ελληνικός Ιχνηλάτης', 'Hellenic Hound'], ['Κρητικός Ιχνηλάτης', 'Cretan Hound'],
    ]],
    ['Γάτα', 'Cat', [
        ['Ημίαιμη', 'Mixed'], ['Κοινή Κοντότριχη', 'Domestic Shorthair'], ['Κοινή Μακρύτριχη', 'Domestic Longhair'],
        ['Περσική', 'Persian'], ['Σιαμέζα', 'Siamese'], ['Βρετανική Κοντότριχη', 'British Shorthair'],
        ['Μέιν Κουν', 'Maine Coon'], ['Ράγκντολ', 'Ragdoll'], ['Σφιγξ', 'Sphynx'], ['Γάτα του Αιγαίου', 'Aegean'],
        ['Σκωτσέζικη Πτυχωτή', 'Scottish Fold'], ['Βεγγάλης', 'Bengal'],
    ]],
    ['Κουνέλι', 'Rabbit', [
        ['Ημίαιμο', 'Mixed'], ['Νάνο κουνέλι', 'Netherland Dwarf'], ['Λιονταράκι', 'Lionhead'], ['Λοπ', 'Holland Lop'],
    ]],
    ['Παπαγάλος', 'Parrot', [
        ['Κοκατίλ', 'Cockatiel'], ['Αυστραλιανό παπαγαλάκι', 'Budgerigar'], ['Αγαπόρνις', 'Lovebird'],
        ['Γκρίζος Αφρικής', 'African Grey'],
    ]],
    ['Χάμστερ', 'Hamster', [
        ['Συριακό', 'Syrian'], ['Νάνο ρωσικό', 'Russian Dwarf'], ['Ρομπορόφσκι', 'Roborovski'],
    ]],
    ['Ινδικό χοιρίδιο', 'Guinea Pig', [
        ['Αμερικανικό', 'American'], ['Αβησσυνιακό', 'Abyssinian'], ['Περουβιανό', 'Peruvian'],
    ]],
    ['Χελώνα', 'Turtle', [
        ['Ελληνική χελώνα', 'Greek Tortoise'], ['Νεροχελώνα', 'Red-eared Slider'],
    ]],
    ['Κουνάβι', 'Ferret', [
        ['Κοινό', 'Standard'],
    ]],
];
