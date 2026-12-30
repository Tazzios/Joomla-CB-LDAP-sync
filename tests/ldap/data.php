<?php
declare(strict_types=1);

/* Verzonnen gebruikers als LDIF, in de vorm waarin Active Directory ze heeft. */

function entry(string $dn, array $attributes): void
{
    echo "dn:: " . base64_encode($dn) . "\n";
    foreach ($attributes as $name => $values) {
        foreach ((array) $values as $value) {
            // Alles in base64: dan hoeft er niets te worden ontsnapt
            echo "$name:: " . base64_encode((string) $value) . "\n";
        }
    }
    echo "\n";
}

function user(string $cn, string $ou, string $username, array $extra = []): string
{
    $dn = "CN=$cn,$ou";
    entry($dn, $extra + [
        'objectClass'        => 'user',
        'objectCategory'     => 'person',
        'cn'                 => str_replace('\\', '', $cn),
        'name'               => str_replace('\\', '', $cn),
        'sn'                 => 'Test',
        'sAMAccountName'     => $username,
        'userAccountControl' => 512,
        'mail'               => "$username@example.invalid",
    ]);
    return $dn;
}

function photo(): string
{
    $image = imagecreatetruecolor(300, 200);
    imagefill($image, 0, 0, imagecolorallocate($image, 200, 40, 40));
    ob_start();
    imagejpeg($image);
    return (string) ob_get_clean();
}

entry('DC=test', ['objectClass' => ['domain'], 'dc' => 'test']);
foreach (['Medewerkers', 'Uitdienst', 'Veel', 'Groepen', 'Leeg', 'Geheim'] as $ou) {
    entry("OU=$ou,DC=test", ['objectClass' => 'organizationalUnit', 'ou' => $ou]);
}
entry('OU=Zuid,OU=Medewerkers,DC=test', ['objectClass' => 'organizationalUnit', 'ou' => 'Zuid']);
entry('CN=sync,DC=test', ['objectClass' => 'person', 'cn' => 'sync', 'sn' => 'sync', 'userPassword' => 'sync-test']);

$jan = user('Jansen\\, Jan', 'OU=Medewerkers,DC=test', 'jjansen', [
    'department' => 'ICT', 'telephoneNumber' => '070-3611234', 'thumbnailPhoto' => photo(),
]);
$zoe = user('Zoë Müller', 'OU=Zuid,OU=Medewerkers,DC=test', 'zmuller', ['department' => "Beheer & Co (Zuid)"]);
user('Piet Uit', 'OU=Medewerkers,DC=test', 'puit', ['userAccountControl' => 514]);
// Geen gebruiker, mag niet meekomen
entry('CN=PC01,OU=Medewerkers,DC=test', [
    'objectClass' => 'computer', 'objectCategory' => 'computer', 'cn' => 'PC01', 'sn' => 'PC01', 'sAMAccountName' => 'PC01$',
]);
$weg = user('Karel Weg', 'OU=Uitdienst,DC=test', 'kweg');
$secret = user('Geheim', 'OU=Geheim,DC=test', 'geheim');

$many = [];
for ($i = 1; $i <= 2500; $i++) {
    $many[] = user("Gebruiker $i", 'OU=Veel,DC=test', "veel$i");
}

// Active Directory geeft de leden van een groep in blokken van 1500: member;range=0-1499, dan member;range=1500-*.
// OpenLDAP kan dat niet, dus hier staan de blokken al zo in de gegevens (en het laatste met een getal, want * mag niet).
$group = ['objectClass' => 'group'];
entry('CN=Klein,OU=Groepen,DC=test', $group + ['cn' => 'Klein', 'member;range=0-1499' => [$jan, $zoe, $secret]]);
entry('CN=Leeg,OU=Groepen,DC=test', $group + ['cn' => 'Leeg']);
entry('CN=Groot,OU=Groepen,DC=test', $group + [
    'cn' => 'Groot', 'member;range=0-1499' => array_slice($many, 0, 1500), 'member;range=1500-2999' => array_slice($many, 1500),
]);
