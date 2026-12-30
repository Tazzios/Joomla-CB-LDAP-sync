<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use GdImage;
use RuntimeException;

/**
 * Avatars van Community Builder: images/comprofiler/<bestand>, met een verkleinde versie tn<bestand>.
 * Zonder tn-bestand toont CB in lijsten de standaardafbeelding.
 */
final class Avatars
{
    /** Grotere afbeeldingen kosten te veel geheugen (GD: ongeveer 5 bytes per pixel). */
    private const MAX_PIXELS = 16_000_000;

    private string $dir;
    /** @var array{large: array{int, int}, thumb: array{int, int}}|null zie avatarSizes */
    private ?array $sizes = null;

    public function __construct(private UserDirectory $directory, private UserStore $store, private array $config)
    {
        $this->dir = rtrim((string) ($config['avatar_dir'] ?? ''), '/\\') . DIRECTORY_SEPARATOR;
    }

    /**
     * CB kolommen voor de avatar; leeg als de huidige avatar moet blijven staan.
     * @return array<string, string|int|null>
     */
    public function fields(int $id, string $username, array $entry): array
    {
        return match (avatarMode($this->config)) {
            'file'  => $this->fromFile($username),
            'ldap'  => $this->fromLdap($id, (string) ($entry['dn'] ?? '')),
            default => [],
        };
    }

    /** Ruimt de bestanden op die fromLdap voor deze gebruiker heeft gemaakt. */
    public function remove(int $id, string $except = ''): bool
    {
        $removed = false;
        foreach (scandir($this->dir) ?: [] as $file) {
            if (preg_match("/^(tn)?(ldap_{$id}_[0-9a-f]+\\.jpg)$/", $file, $m) && $m[2] !== $except) {
                $removed = @unlink($this->dir . $file) || $removed;
            }
        }
        return $removed;
    }

    private function fromFile(string $username): array
    {
        $file = $username . ($this->config['avatar_ext'] ?? '.png');
        if (basename($file) !== $file || !is_file($this->dir . $file)) {
            return [];
        }
        $thumb = $this->dir . 'tn' . $file;
        if (extension_loaded('gd') && (!is_file($thumb) || filemtime($thumb) < filemtime($this->dir . $file))) {
            $this->save($this->fit($this->decode((string) file_get_contents($this->dir . $file)), 'thumb'), $thumb);
        }
        return ['avatar' => $file, 'avatarapproved' => 1];
    }

    private function fromLdap(int $id, string $dn): array
    {
        // Per gebruiker gelezen: alle foto's tegelijk ophalen kost te veel geheugen
        $attribute = strtolower(avatarAttribute($this->config));
        $entry = $this->directory->read($dn, [$attribute]);
        if ($entry === null) {
            throw new RuntimeException(msg('PHOTO_UNREADABLE'));
        }
        // Niet via attr(): trim zou de afbeelding beschadigen
        $data = (string) ($entry[$attribute][0] ?? '');
        if ($data === '') {
            // Alleen een eerder uit LDAP gezette avatar weghalen, niet een eigen upload
            return $this->remove($id) ? ['avatar' => null, 'avatarapproved' => 1] : [];
        }

        // Andere foto of afmetingen = andere naam, anders blijft de oude in de browsercache staan
        $file = "ldap_{$id}_" . substr(hash('sha256', $data . json_encode($this->sizes())), 0, 12) . '.jpg';
        if (!is_file($this->dir . $file) || !is_file($this->dir . 'tn' . $file)) {
            // Opnieuw opslaan, zodat alleen echte afbeeldingen op de site komen
            $image = $this->decode($data);
            $this->save($this->fit($image, 'thumb'), $this->dir . 'tn' . $file);
            $this->save($this->fit($image, 'large'), $this->dir . $file);
        }
        $this->remove($id, $file);
        return ['avatar' => $file, 'avatarapproved' => 1];
    }

    private function decode(string $data): GdImage
    {
        $size = @getimagesizefromstring($data);
        if (!$size) {
            throw new RuntimeException(msg('PHOTO_INVALID'));
        }
        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw new RuntimeException(msg('PHOTO_TOO_LARGE', $size[0], $size[1]));
        }
        return @imagecreatefromstring($data) ?: throw new RuntimeException(msg('PHOTO_INVALID'));
    }

    private function sizes(): array
    {
        return $this->sizes ??= avatarSizes(...$this->store->cbAvatarParams());
    }

    /** Verkleint tot de afmetingen van CB, met behoud van verhouding; kleinere afbeeldingen blijven even groot. */
    private function fit(GdImage $image, string $size): GdImage
    {
        [$width, $height] = $this->sizes()[$size];
        $scale = min(1, $width / imagesx($image), $height / imagesy($image));
        return $this->resize($image, max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale)));
    }

    /** @param bool $white witte achtergrond in plaats van doorzichtig (voor jpg) */
    private function resize(GdImage $image, int $width, int $height, bool $white = false): GdImage
    {
        $new = imagecreatetruecolor($width, $height);
        imagealphablending($new, $white);
        imagesavealpha($new, !$white);
        imagefill($new, 0, 0, imagecolorallocatealpha($new, 255, 255, 255, $white ? 0 : 127));
        imagecopyresampled($new, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        return $new;
    }

    private function save(GdImage $image, string $path): void
    {
        // Eerst apart opslaan, zodat er nooit een half bestand staat
        $temp = $path . '.tmp';
        $ok = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => @imagejpeg($this->resize($image, imagesx($image), imagesy($image), true), $temp, 90),
            'png'         => @imagepng($image, $temp),
            'gif'         => @imagegif($image, $temp),
            'webp'        => @imagewebp($image, $temp),
            default       => false,
        };
        if (!$ok || !@rename($temp, $path)) {
            @unlink($temp);
            throw new RuntimeException(msg('FILE_WRITE', basename($path)));
        }
    }
}
