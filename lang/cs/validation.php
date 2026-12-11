<?php

declare(strict_types=1);

return [
    'required' => 'Pole :attribute je povinné.',
    'email' => 'Pole :attribute musí obsahovat platný e-mail.',
    'string' => 'Pole :attribute musí obsahovat text.',
    'confirmed' => 'Potvrzení pole :attribute se neshoduje.',
    'unique' => 'Hodnota pole :attribute se již používá.',
    'array' => 'Pole :attribute musí obsahovat seznam.',
    'enum' => 'Hodnota pole :attribute není platná.',
    'in' => 'Pole :attribute obsahuje nepodporovanou hodnotu.',
    'distinct' => 'Hodnoty pole :attribute se nesmějí opakovat.',
    'min' => ['string' => 'Pole :attribute musí mít alespoň :min znaků.', 'array' => 'Vyberte alespoň :min položku.'],
    'max' => ['string' => 'Pole :attribute může mít nejvýše :max znaků.', 'array' => 'Vyberte nejvýše :max položky.'],
    'attributes' => ['name' => 'jméno', 'email' => 'e-mail', 'password' => 'heslo', 'code' => 'ověřovací kód', 'categories' => 'oblasti', 'url' => 'adresa webu'],
];
