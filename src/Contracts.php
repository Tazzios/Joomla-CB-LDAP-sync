<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

/** Bron van gebruikers (LDAP). */
interface UserDirectory
{
    /**
     * @param string $type 'o' = OU, 'c' = container, 'g' = groep
     * @return array<int, array> LDAP entries met attribuutnamen in kleine letters
     */
    public function users(string $dn, string $type, array $attributes): array;
    /** Leest de attributen van één object; null als dat niet lukt. */
    public function read(string $dn, array $attributes): ?array;
}

/** Opslag van Joomla gebruikers en CB profielen. */
interface UserStore
{
    /** @return string[] kolomnamen van de CB profieltabel */
    public function cbColumns(): array;
    /** @return array{0: string, 1: string} params (JSON) van het CB veld avatar en van de algemene CB configuratie */
    public function cbAvatarParams(): array;
    public function userId(string $username): ?int;
    public function isActive(string $username): bool;
    /** @return string waarom de opslag deze gegevens zou weigeren (leeg = goed); $id is null voor een nieuwe gebruiker */
    public function refusal(?int $id, string $username, string $name, string $email): string;
    public function createUser(string $username, string $name, string $email, int $groupId, string $params): int;
    /**
     * Huidige gegevens: joomla_name, joomla_email, joomla_block en de gevraagde CB kolommen (null als er nog geen profiel is).
     * @param string[] $columns
     * @return array<string, string|int|null>
     */
    public function current(int $id, array $columns): array;
    /** @return bool of er iets gewijzigd is */
    public function updateUser(int $id, string $name, string $email): bool;
    public function blockUser(string $username): bool;
    /** Verwijdert gebruiker en CB profiel definitief; weigert Super Users met een exception. */
    public function deleteUser(int $id): void;
    public function isSuperUser(int $id): bool;
    /**
     * Onthoudt wanneer de sync deze gebruiker voor het laatst als actief zag.
     * @param bool $refresh false = alleen vastleggen als er nog niets staat (gebruiker is niet actief)
     */
    public function markSynced(int $id, bool $refresh): void;
    /**
     * Gebruikers die ooit door de sync zijn gezien, maar $days dagen niet actief gesynchroniseerd én niet ingelogd zijn.
     * @param int[] $excludeGroups leden van deze Joomla groepen (rechtstreeks) overslaan
     * @return array<int, string> id => gebruikersnaam
     */
    public function orphans(int $days, array $excludeGroups): array;
    public function ensureCbProfile(int $id): void;
    /**
     * Werkt lastupdatedate alleen bij als er een veld verandert of $touch waar is.
     * @param array<string, string|int|null> $fields
     * @param bool $touch de Joomla gebruiker zelf is gewijzigd
     * @return bool of er iets gewijzigd is
     */
    public function updateCbProfile(int $id, array $fields, bool $touch): bool;
}
