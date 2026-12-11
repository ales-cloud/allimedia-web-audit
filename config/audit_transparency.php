<?php

declare(strict_types=1);

return [
    'version' => '2026-10-15.10e.1',
    'default' => [
        'method' => 'Vyhodnocení uložených odpovědí a odvozených údajů omezeného vzorku.',
        'importance' => 'Význam závisí na účelu stránky. Zjištění popisuje pouze analyzovaný vzorek, nikoli kvalitu celého webu.',
        'manual' => 'Otevřete zdrojový kód příslušné stránky a porovnejte uvedené údaje. Síťové údaje ověřte v panelu Síť vývojářských nástrojů prohlížeče.',
    ],
    'profiles' => [
        'browser.' => [
            'method' => 'Playwright/Chromium se sandboxem a bez vlastní sítě; axe-core 4.11.0. Zdroj rozlišuje offline HTML a brokerem získané povolené prostředky. Pevný CSS viewport, DPR 1, bez automatického mobilního oddálení.',
            'importance' => 'Výsledek je pozorování tohoto omezeného vykreslení. Nenačtené styly a zdroje mohou změnit geometrii, kontrast i výkon. Nejde o úplné měření webu nebo WCAG certifikaci.',
            'manual' => 'Otevřete skutečný web ve stejném viewportu, zkontrolujte načtení zdrojů a porovnejte geometrii. Dotykové cíle posuďte včetně rozestupů a výjimek WCAG; ověřte klávesnici a čtečku obrazovky.',
        ],
        'aeo.llms.' => [
            'method' => 'HTTP stav a offline rozbor získaného llms.txt parserem Markdown; odkazy se nestahují.',
            'importance' => 'llms.txt je dobrovolný podklad. Jeho absence není chyba webu, nesnižuje hodnocení a nezaručuje ani nevylučuje citování AI.',
            'manual' => 'Pokud soubor provozujete, otevřete /llms.txt na vlastním webu a porovnejte stav, MIME a strukturu Markdown. Bez souboru není nutná oprava.',
        ],
        'aeo.robots.' => [
            'method' => 'Vyhodnocení získaného robots.txt pro identifikátor a cestu stávajícím parserem.',
            'importance' => 'Povolení ani blokování není samo o sobě známkou kvality. Trénování, vyhledávání a uživatelsky iniciovaný přístup mají odlišný účel; žádné povolení nezaručuje citaci.',
            'manual' => 'Porovnejte /robots.txt a dokumentaci daného identifikátoru. Google-Extended je řízení použití dat, nikoli samostatný HTTP crawler.',
        ],
        'aeo.content.' => [
            'method' => 'Offline DOM rozbor hlavního obsahu a českých i anglických výrazů; orientační heuristika.',
            'importance' => 'Srozumitelná struktura může usnadnit orientaci. Počet prvků neprokazuje odbornost, správnost odpovědi ani shodu s uživatelským záměrem.',
            'manual' => 'Přečtěte hlavní obsah a úvod. Posuďte, zda odpovědi dávají smysl samy o sobě; počty nadpisů, seznamů či tabulek porovnejte ve zdrojovém HTML.',
        ],
        'aeo.faq.' => [
            'method' => 'Offline porovnání otázek a sousedních odpovědí v uloženém DOM; orientační heuristika.',
            'importance' => 'Prázdné či opakované otázky mohou zhoršit čitelnost. FAQ není povinné a syntaktická kontrola neposuzuje pravdivost odpovědí.',
            'manual' => 'Porovnejte otázky s bezprostředně následujícími odpověďmi. Ručně ověřte případné opakování i obsahovou správnost.',
        ],
        'aeo.entities.' => [
            'method' => 'Offline rozbor podporovaných JSON-LD a Microdata entit a vztahů; bez externího ověřování.',
            'importance' => 'Konzistentní deklarace pomáhají popsat provozovatele a obsah. Samy neprokazují důvěryhodnost ani oficiální E-E-A-T skóre.',
            'manual' => 'Porovnejte deklarace entit, @id a vztahů se zdrojovým HTML. Externí profily a odbornost tento audit nepotvrzuje.',
        ],
        'aeo.product.' => [
            'method' => 'Offline porovnání podporovaných produktových deklarací s dostupným zdrojovým HTML.',
            'importance' => 'Konzistentní produktové informace pomáhají pochopení nabídky. Na neproduktové stránce se kontrola nevztahuje; skutečné ceny a recenze externě neověřujeme.',
            'manual' => 'Na produktové stránce porovnejte Product a Offer s viditelným názvem, cenou, měnou a dostupností. Zohledněte dynamické změny a JavaScript.',
        ],
        'structured.' => [
            'method' => 'Offline syntaktický rozbor JSON-LD a podporovaných Microdata profilů.',
            'importance' => 'Platná strukturovaná data pomáhají interpretovat obsah. Nezaručují rozšířený výsledek vyhledávání ani citaci AI.',
            'manual' => 'Porovnejte zdrojová strukturovaná data s viditelným obsahem; validátory mohou podporovat širší profil než tento audit.',
        ],
    ],
];
