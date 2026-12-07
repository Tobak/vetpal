<?php

/**
 * Predefined species and breeds: what a new clinic starts with
 * (App\Services\ReferenceDataService), and what the quick start's «more
 * breeds» list adds to (App\Services\QuickStartService).
 *
 * Format: [[el, en, es, it], [breed, …]], a breed being [el, en, es, it] and,
 * where it is a country's own, a fifth element naming the languages of the
 * clinics that start with it — a Greek practice sees Cretan Hounds, a Spanish
 * one Galgos. Everything without one is everybody's.
 *
 * A clinic's row takes the name in the language it was opened in and the
 * English one beside it: that is what lets a CSV written in English be matched
 * on import, and what an English reader is shown (Registry `display_en`). The
 * English names are also the keys of breed_photos.php, so they do not change.
 */
return [
    [['Σκύλος', 'Dog', 'Perro', 'Cane'], [
        ['Ημίαιμο', 'Mixed', 'Mestizo', 'Meticcio'],
        ['Λαμπραντόρ', 'Labrador', 'Labrador', 'Labrador'],
        ['Γκόλντεν Ρετρίβερ', 'Golden Retriever', 'Golden Retriever', 'Golden Retriever'],
        ['Γερμανικός Ποιμενικός', 'German Shepherd', 'Pastor alemán', 'Pastore tedesco'],
        ['Μπιγκλ', 'Beagle', 'Beagle', 'Beagle'],
        ['Τσιουάουα', 'Chihuahua', 'Chihuahua', 'Chihuahua'],
        ['Κανίς', 'Poodle', 'Caniche', 'Barboncino'],
        ['Χάσκι Σιβηρίας', 'Siberian Husky', 'Husky siberiano', 'Siberian Husky'],
        ['Γιορκσάιρ Τεριέ', 'Yorkshire Terrier', 'Yorkshire Terrier', 'Yorkshire Terrier'],
        ['Γαλλικό Μπουλντόγκ', 'French Bulldog', 'Bulldog francés', 'Bouledogue francese'],
        ['Κόκερ Σπάνιελ', 'Cocker Spaniel', 'Cocker Spaniel', 'Cocker Spaniel'],
        ['Ροτβάιλερ', 'Rottweiler', 'Rottweiler', 'Rottweiler'],
        ['Μάλτεζ', 'Maltese', 'Bichón maltés', 'Maltese'],
        ['Μπόρντερ Κόλεϊ', 'Border Collie', 'Border Collie', 'Border Collie'],
        ['Ελληνικός Ποιμενικός', 'Greek Shepherd', 'Pastor griego', 'Pastore greco', ['el']],
        ['Ελληνικός Ιχνηλάτης', 'Hellenic Hound', 'Sabueso helénico', 'Segugio ellenico', ['el']],
        ['Κρητικός Ιχνηλάτης', 'Cretan Hound', 'Sabueso cretense', 'Segugio cretese', ['el']],
        ['Ποντένκο της Ίμπιζα', 'Ibizan Hound', 'Podenco ibicenco', 'Podenco di Ibiza', ['es']],
        ['Ισπανικό Γκάλγκο', 'Spanish Greyhound', 'Galgo español', 'Levriero spagnolo', ['es']],
        ['Ισπανικό Μαστίφ', 'Spanish Mastiff', 'Mastín español', 'Mastino spagnolo', ['es']],
        ['Ισπανικός Σκύλος Νερού', 'Spanish Water Dog', 'Perro de agua español', 'Cane da acqua spagnolo', ['es']],
        ['Μποδεγκέρο της Ανδαλουσίας', 'Andalusian Ratter', 'Bodeguero andaluz', 'Bodeguero andaluso', ['es']],
        ['Κάνε Κόρσο', 'Cane Corso', 'Cane Corso', 'Cane Corso', ['it']],
        ['Ποιμενικός Μαρέμμας', 'Maremma Sheepdog', 'Pastor de Maremma', 'Pastore maremmano-abruzzese', ['it']],
        ['Λαγκότο Ρομανιόλο', 'Lagotto Romagnolo', 'Lagotto romagnolo', 'Lagotto romagnolo', ['it']],
        ['Ιταλικό Βολπίνο', 'Volpino Italiano', 'Volpino italiano', 'Volpino italiano', ['it']],
        ['Ιταλικό Μπράκο', 'Bracco Italiano', 'Braco italiano', 'Bracco italiano', ['it']],
    ]],
    [['Γάτα', 'Cat', 'Gato', 'Gatto'], [
        ['Ημίαιμη', 'Mixed', 'Mestizo', 'Meticcio'],
        ['Κοινή Κοντότριχη', 'Domestic Shorthair', 'Común de pelo corto', 'Europeo a pelo corto'],
        ['Κοινή Μακρύτριχη', 'Domestic Longhair', 'Común de pelo largo', 'Domestico a pelo lungo'],
        ['Περσική', 'Persian', 'Persa', 'Persiano'],
        ['Σιαμέζα', 'Siamese', 'Siamés', 'Siamese'],
        ['Βρετανική Κοντότριχη', 'British Shorthair', 'Británico de pelo corto', 'British Shorthair'],
        ['Μέιν Κουν', 'Maine Coon', 'Maine Coon', 'Maine Coon'],
        ['Ράγκντολ', 'Ragdoll', 'Ragdoll', 'Ragdoll'],
        ['Σφιγξ', 'Sphynx', 'Sphynx', 'Sphynx'],
        ['Γάτα του Αιγαίου', 'Aegean', 'Gato del Egeo', 'Gatto dell’Egeo', ['el']],
        ['Σκωτσέζικη Πτυχωτή', 'Scottish Fold', 'Scottish Fold', 'Scottish Fold'],
        ['Βεγγάλης', 'Bengal', 'Bengalí', 'Bengala'],
    ]],
    [['Κουνέλι', 'Rabbit', 'Conejo', 'Coniglio'], [
        ['Ημίαιμο', 'Mixed', 'Mestizo', 'Meticcio'],
        ['Νάνο κουνέλι', 'Netherland Dwarf', 'Enano holandés', 'Nano olandese'],
        ['Λιονταράκι', 'Lionhead', 'Cabeza de león', 'Testa di leone'],
        ['Λοπ', 'Holland Lop', 'Belier holandés', 'Ariete olandese'],
    ]],
    [['Παπαγάλος', 'Parrot', 'Loro', 'Pappagallo'], [
        ['Κοκατίλ', 'Cockatiel', 'Ninfa', 'Calopsite'],
        ['Αυστραλιανό παπαγαλάκι', 'Budgerigar', 'Periquito', 'Pappagallino ondulato'],
        ['Αγαπόρνις', 'Lovebird', 'Inseparable', 'Inseparabile'],
        ['Γκρίζος Αφρικής', 'African Grey', 'Yaco', 'Cenerino'],
    ]],
    [['Χάμστερ', 'Hamster', 'Hámster', 'Criceto'], [
        ['Συριακό', 'Syrian', 'Sirio', 'Siriano'],
        ['Νάνο ρωσικό', 'Russian Dwarf', 'Ruso enano', 'Russo nano'],
        ['Ρομπορόφσκι', 'Roborovski', 'Roborovski', 'Roborovski'],
    ]],
    [['Ινδικό χοιρίδιο', 'Guinea Pig', 'Cobaya', 'Porcellino d’India'], [
        ['Αμερικανικό', 'American', 'Americano', 'Americano'],
        ['Αβησσυνιακό', 'Abyssinian', 'Abisinio', 'Abissino'],
        ['Περουβιανό', 'Peruvian', 'Peruano', 'Peruviano'],
    ]],
    [['Χελώνα', 'Turtle', 'Tortuga', 'Tartaruga'], [
        ['Ελληνική χελώνα', 'Greek Tortoise', 'Tortuga mora', 'Testuggine greca'],
        ['Νεροχελώνα', 'Red-eared Slider', 'Tortuga de orejas rojas', 'Tartaruga dalle orecchie rosse'],
    ]],
    [['Κουνάβι', 'Ferret', 'Hurón', 'Furetto'], [
        ['Κοινό', 'Standard', 'Común', 'Comune'],
    ]],
    // The animals a small-animal practice sees less often, and the farm
    // animals a mixed one does [460]: everybody's, so a clinic opened now has
    // them and an older one adds them from the quick start's «more» list.
    [['Τσιντσιλά', 'Chinchilla', 'Chinchilla', 'Cincillà'], [
        ['Τυπική γκρι', 'Standard Grey', 'Gris estándar', 'Grigio standard'],
    ]],
    [['Αρουραίος', 'Rat', 'Rata', 'Ratto'], [
        ['Κατοικίδιος', 'Fancy Rat', 'Rata doméstica', 'Ratto domestico'],
    ]],
    [['Καναρίνι', 'Canary', 'Canario', 'Canarino'], [
        ['Κοινό', 'Common', 'Común', 'Comune'],
    ]],
    [['Περιστέρι', 'Pigeon', 'Paloma', 'Piccione'], [
        ['Ταχυδρομικό', 'Racing Pigeon', 'Paloma mensajera', 'Piccione viaggiatore'],
    ]],
    [['Σαύρα', 'Lizard', 'Lagarto', 'Lucertola'], [
        ['Πογκόνα', 'Bearded Dragon', 'Dragón barbudo', 'Drago barbuto'],
        ['Γκέκο λεοπάρδαλη', 'Leopard Gecko', 'Gecko leopardo', 'Geco leopardino'],
        ['Πράσινο ιγκουάνα', 'Green Iguana', 'Iguana verde', 'Iguana verde'],
    ]],
    [['Φίδι', 'Snake', 'Serpiente', 'Serpente'], [
        ['Βασιλικός πύθωνας', 'Ball Python', 'Pitón real', 'Pitone reale'],
        ['Φίδι του καλαμποκιού', 'Corn Snake', 'Serpiente del maíz', 'Serpente del grano'],
    ]],
    [['Άλογο', 'Horse', 'Caballo', 'Cavallo'], [
        ['Ημίαιμο', 'Mixed', 'Mestizo', 'Meticcio'],
        ['Αραβικό', 'Arabian', 'Árabe', 'Purosangue arabo'],
        ['Αγγλικό καθαρόαιμο', 'Thoroughbred', 'Pura sangre inglés', 'Purosangue inglese'],
        ['Πόνι', 'Pony', 'Poni', 'Pony'],
        ['Πόνι της Σκύρου', 'Skyros Pony', 'Poni de Skyros', 'Pony di Skyros', ['el']],
        ['Ανδαλουσιανό', 'Andalusian', 'Pura raza española', 'Andaluso', ['es']],
        ['Μαρεμμάνο', 'Maremmano', 'Maremmano', 'Maremmano', ['it']],
    ]],
    [['Κατσίκα', 'Goat', 'Cabra', 'Capra'], [
        ['Ημίαιμη', 'Mixed', 'Mestiza', 'Meticcia'],
        ['Νάνα κατσίκα', 'Pygmy Goat', 'Cabra enana', 'Capra nana'],
    ]],
    [['Πρόβατο', 'Sheep', 'Oveja', 'Pecora'], [
        ['Ημίαιμο', 'Mixed', 'Mestiza', 'Meticcia'],
    ]],
    [['Χοίρος', 'Pig', 'Cerdo', 'Maiale'], [
        ['Μίνι γουρουνάκι', 'Mini Pig', 'Cerdo vietnamita', 'Maialino vietnamita'],
    ]],
];
