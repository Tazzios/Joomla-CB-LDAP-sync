<?php

declare(strict_types=1);

namespace Tazzios\Plugin\Task\CbLdapSync\Store;

defined('_JEXEC') or die;

/** Wat via de API van Joomla gaat in plaats van met SQL, zodat andere extensies er ook van weten. */
interface UserApi
{
    /**
     * @param array{username: string, name: string, email: string, group: int, params: string} $data
     * @return int id van de nieuwe gebruiker
     */
    public function create(array $data): int;
    /**
     * @param array{name?: string, email?: string, block?: int} $data
     * @return bool of er iets gewijzigd is
     */
    public function update(int $id, array $data): bool;
    /**
     * @param array{username: string, name: string, email: string} $data
     * @return string waarom Joomla deze gegevens zou weigeren (leeg = goed)
     */
    public function check(?int $id, array $data): string;
    public function delete(int $id): void;
    public function isSuperUser(int $id): bool;
}
