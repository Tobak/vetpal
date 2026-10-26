<?php

/*
 * Sample patient photos by species and breed (English names, as in database/data/reference_data.php):
 * Wikimedia Commons files under free licences (CC0, public domain, CC BY, CC BY-SA), picked by hand
 * as clear photos of one animal of that breed. Patients of the same breed get them in turn.
 * Used by `php artisan vetpal:breed-photos`, which re-checks each licence and stores the credit.
 * "Species|Mixed" also serves patients whose breed has no list.
 */
return [
    'Cat|Domestic Shorthair' => [
        'File:2020-06-29 Katzen Bayern 104.jpg',
        'File:2020-06-29 Katzen Bayern 03.jpg',
        'File:2020-06-29 Katzen Bayern 58.jpg',
        'File:2020-06-29 Katzen Bayern 42.jpg',
    ],
    'Cat|Mixed' => [
        'File:AUNTOFTIGER.jpg',
    ],
    'Cat|Persian' => [
        'File:DSC 0057 (3754805474).jpg',
        'File:Gato persa.jpg',
        'File:Gato persa escalera.jpg',
    ],
    'Cat|Siamese' => [
        'File:Blue Eyes (27408857786).jpg',
        'File:Cat flehmen response.jpg',
    ],
    'Dog|Chihuahua' => [
        'File:0h, running Bucky.jpg',
        'File:3B3F4948-4AFF-4C736FAD5353643Ckobe.jpg',
        'File:(chihuahua) Lana Manas le 19 août 2021 avec oreille levée.jpg',
    ],
    'Dog|Golden Retriever' => [
        'File:- panoramio - Lub0t (8).jpg',
        'File:02014 Der weiße Hund von Sanok.JPG',
    ],
    'Dog|Labrador' => [
        'File:Apollo, big paws, on the front porch..jpg',
        'File:Brandi2.jpg',
        'File:A Labrador Retriever in Aurora, Colorado.jpg',
    ],
    'Dog|Mixed' => [
        'File:"Owczarek dolnośląski" ;-) (2026-06-19).jpg',
        'File:100% Mutt.jpg',
    ],
    'Dog|Poodle' => [
        'File:2009 - panoramio - 蒋鹏飞.jpg',
    ],
    'Dog|Siberian Husky' => [
        'File:3217-siberian-husky-dog (20314366700).jpg',
        'File:3218-siberian-husky-dog (19881570453).jpg',
        'File:725601.gross.jpg',
        'File:3 Beautiful Huskies by the Congo River enjoying the shade of the Avocado Tree.jpg',
    ],
    'Hamster|Russian Dwarf' => [
        'File:Dwarf campbell hamster male 2012.jpg',
        'File:Cricetidae Phodopus campbelli 4.jpg',
        'File:Campbell\'s Hamster (redeys).jpg',
        'File:Campbell hamster 4.jpg',
    ],
    'Parrot|Budgerigar' => [
        'File:Budgerigar 3 (20126648588).jpg',
    ],
    'Parrot|Cockatiel' => [
        'File:Cockatiel 3.jpg',
    ],
    'Rabbit|Netherland Dwarf' => [
        'File:A bunny too serious (7376453146).jpg',
        'File:4-Week-Old Netherlands Dwarf Rabbit.JPG',
        'File:Alsleben (Saale), Kaninchenausstellung 2023, Hermelin.jpg',
    ],
];
