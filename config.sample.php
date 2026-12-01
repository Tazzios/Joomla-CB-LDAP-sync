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
     * Naam, e-mail en avatar worden altijd door het script gezet (niet hier).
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

    // Map met avatars (images/comprofiler van de Joomla site), met afsluitende slash
    'avatar_dir' => '/var/www/joomla/images/comprofiler/',
    'avatar_ext' => '.png',
];
