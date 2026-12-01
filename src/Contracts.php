<?php
declare(strict_types=1);

/** Bron van gebruikers (LDAP). */
interface UserDirectory
{
    /**
     * @param string $type 'o' = OU, 'c' = container, 'g' = groep
     * @return array<int, array> LDAP entries met attribuutnamen in kleine letters
     */
    public function users(string $dn, string $type, array $attributes): array;
}

/** Opslag van Joomla gebruikers en CB profielen. */
interface UserStore
{
    /** @return string[] kolomnamen van de CB profieltabel */
    public function cbColumns(): array;
    public function userId(string $username): ?int;
    public function isActive(string $username): bool;
    public function createUser(string $username, string $name, string $email, int $groupId, string $params): int;
    public function updateUser(int $id, string $name, string $email): void;
    public function blockUser(string $username): bool;
    public function ensureCbProfile(int $id): void;
    /** @param array<string, string|int|null> $fields */
    public function updateCbProfile(int $id, array $fields): void;
}
