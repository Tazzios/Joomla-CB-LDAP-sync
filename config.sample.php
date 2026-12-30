<?php
/*
 * Kopieer dit bestand naar config.php en vul de waarden in.
 * Copy this file to config.php and fill in the values.
 * config.php bevat wachtwoorden: zet het buiten de webroot of blokkeer webtoegang.
 * Wachtwoorden kunnen ook via omgevingsvariabelen LDAP_PASSWORD en DB_PASSWORD.
 */
return [
    'ldap' => [
        // Alleen een URI, poort zit in de URI (ldaps:// = 636)
        'uri'      => 'ldaps://DOMAINSERVER:636',
        'user'     => 'SERVICEACCOUNT@DOMAIN.LOCAL',
        'password' => getenv('LDAP_PASSWORD') ?: 'PASSWORD',
        // Optioneel: pad naar CA-certificaat voor ldaps (leeg = systeemstandaard)
        'ca_cert'  => '',
    ],

    // Bronnen met actieve gebruikers. type: 'o' = OU, 'c' = container, 'g' = groep
    'sources' => [
        ['dn' => 'OU=OUEXAMPLE,OU=OUEXAMPLE,DC=DCEXAMPLE,DC=DCEXAMPLE,DC=DCEXAMPLE', 'type' => 'o'],
    ],

    // Bronnen waarvan de gebruikers in Joomla geblokkeerd moeten worden
    'disabled_sources' => [
        ['dn' => 'OU=Accounts Disabled,DC=DCEXAMPLE,DC=DCEXAMPLE', 'type' => 'o'],
    ],

    // Bronnen waarvan de gebruikers definitief uit Joomla en CB verwijderd worden (niet terug te draaien).
    // Super Users en gebruikers die ook in 'sources' staan worden nooit verwijderd.
    'deleted_sources' => [
        // ['dn' => 'OU=Accounts Deleted,DC=DCEXAMPLE,DC=DCEXAMPLE', 'type' => 'o'],
    ],

    // Gebruikers die de sync kent, maar die 'days' dagen niet actief in LDAP stonden én niet hebben ingelogd.
    // Super Users en accounts die nooit via de sync zijn gekomen blijven altijd staan.
    'orphans' => [
        'action'         => 'none',  // none, disable (uitschakelen) of delete (definitief verwijderen)
        'days'           => 90,
        'exclude_groups' => [],      // id's van Joomla groepen
        'exclude_users'  => [],      // gebruikersnamen
    ],

    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'user'     => 'joomla',
        'password' => getenv('DB_PASSWORD') ?: 'PASSWORD',
        'name'     => 'joomla',
        // Volledige Joomla tabelprefix INCLUSIEF underscore, zoals $dbprefix in configuration.php
        'prefix'   => 'jos_',
    ],

    'joomla' => [
        // Groep voor nieuwe gebruikers (2 = Registered)
        'default_group' => 2,
        // params voor nieuwe gebruikers (JSON)
        'user_params'   => '{}',
    ],

    /*
     * Koppeling van LDAP attributen aan kolommen van de CB tabel (#__comprofiler).
     * De kolommen hieronder zijn voorbeelden: cb_* zijn eigen CB velden die op jouw site moeten bestaan
     * (--check-config controleert dat). Verwijder wat je niet gebruikt, of voeg eigen velden toe.
     *
     * 'cb_kolom' => 'ldapattribuut'
     * 'cb_kolom' => [
     *     'attribute' => 'ldapattribuut',
     *     'transform' => 'last:3',   // last:N, first:N, lower, upper (een tekst of een lijst)
     *     'replace'   => ['zoek' => 'vervang'],  // tekstvervanging, daarna trim
     *     'default'   => '',         // als het attribuut leeg of afwezig is
     * ]
     *
     * Naam en e-mail worden altijd door het script gezet (niet hier).
     */
    'field_map' => [
        'firstname'            => 'givenname',
        'middlename'           => 'middlename',
        'cb_achternaam'        => 'sn',
        'cb_persoonlijketitel' => 'personaltitle',
        'cb_kantoor'           => 'physicaldeliveryofficename',
        'cb_afdeling'          => 'department',
        'cb_telefoonnummer'    => 'telephonenumber',
        'cb_telnrkort'         => ['attribute' => 'telephonenumber', 'transform' => 'last:3'],
        'cb_functiebenaming'   => [
            'attribute' => 'title',
            'replace'   => ['medewerker ' => 'Mdw. ', ' medewerker' => ''],
        ],
        'cb_Data'              => 'Custom-data',
    ],

    /*
     * Avatar: 'none' = niet aanpassen, 'file' = <gebruikersnaam><avatar_ext> in avatar_dir,
     * 'ldap' = foto uit avatar_attribute (vereist ext-gd en schrijfrechten op avatar_dir).
     * Gebruikers zonder foto houden hun huidige avatar.
     */
    'avatar_mode' => 'file',
    'avatar_attribute' => 'thumbnailPhoto',
    // Map met avatars (images/comprofiler van de Joomla site), met afsluitende slash
    'avatar_dir' => '/var/www/joomla/images/comprofiler/',
    'avatar_ext' => '.png',
];
