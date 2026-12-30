<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/FakeStore.php';
require_once __DIR__ . '/FakeDirectory.php';

#[RequiresPhpExtension('gd')]
final class AvatarsTest extends TestCase
{
    private string $dir;
    private FakeStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cbldapsync-avatars-' . getmypid();
        mkdir($this->dir);
        $this->store = new FakeStore();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob("$this->dir/*"));
        rmdir($this->dir);
    }

    private function image(int $width, int $height, int $color = 0xFF0000, string $type = 'png'): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, $color);
        ob_start();
        ("image$type")($image);
        return ob_get_clean();
    }

    private function fields(array $config, string $photo = '', string $username = 'jan'): array
    {
        $entry = FakeDirectory::entry('jan', '512', $photo === '' ? [] : ['thumbnailphoto' => [0 => $photo]]);
        return (new Avatars(new FakeDirectory(['OU=a' => [$entry]]), $this->store, $config + ['avatar_dir' => $this->dir]))->fields(7, $username, $entry);
    }

    private function files(): array
    {
        return array_values(array_diff(scandir($this->dir), ['.', '..']));
    }

    public function testNoneLeavesAvatarAlone(): void
    {
        file_put_contents("$this->dir/jan.png", $this->image(10, 10));
        $this->assertSame([], $this->fields(['avatar_mode' => 'none'], $this->image(10, 10)));
        $this->assertSame(['jan.png'], $this->files());
    }

    public function testFileIsLinkedWithThumbnail(): void
    {
        foreach (['png', 'jpeg', 'gif', 'webp'] as $type) {
            file_put_contents("$this->dir/jan.$type", $this->image(400, 200, type: $type));
            $this->assertSame(['avatar' => "jan.$type", 'avatarapproved' => 1], $this->fields(['avatar_ext' => ".$type"]));
            $size = getimagesize("$this->dir/tnjan.$type");
            $this->assertSame([80, 40, "image/$type"], [$size[0], $size[1], $size['mime']]);
        }
    }

    public function testMissingFileAndPathInUsernameKeepAvatar(): void
    {
        $this->assertSame([], $this->fields([]));
        file_put_contents("$this->dir/jan.png", $this->image(10, 10));
        $this->assertSame([], $this->fields([], username: '../' . basename($this->dir) . '/jan'));
    }

    public function testLdapPhotoIsStoredReplacedAndRemoved(): void
    {
        $config = ['avatar_mode' => 'ldap'];
        file_put_contents("$this->dir/eigen.jpg", 'x');
        file_put_contents("$this->dir/ldap_77_abc.jpg", 'x');

        $first = $this->fields($config, $this->image(300, 600))['avatar'];
        $this->assertMatchesRegularExpression('/^ldap_7_[0-9a-f]{12}\.jpg$/', $first);
        $this->assertSame([80, 160], array_slice(getimagesize("$this->dir/$first"), 0, 2));
        $this->assertSame([40, 80], array_slice(getimagesize("$this->dir/tn$first"), 0, 2));
        $this->assertSame($first, $this->fields($config, $this->image(300, 600))['avatar']);

        $second = $this->fields($config, $this->image(300, 600, 0x00FF00))['avatar'];
        $this->assertNotSame($first, $second);
        $this->assertSame(['eigen.jpg', 'ldap_77_abc.jpg', $second, "tn$second"], $this->files());

        $this->assertSame(['avatar' => null, 'avatarapproved' => 1], $this->fields($config));
        $this->assertSame(['eigen.jpg', 'ldap_77_abc.jpg'], $this->files());
        // Daarna blijft een eigen avatar met rust
        $this->assertSame([], $this->fields($config));
    }

    public function testLdapPhotoFollowsCommunityBuilderSizes(): void
    {
        $config = ['avatar_mode' => 'ldap'];
        $old = $this->fields($config, $this->image(400, 400))['avatar'];
        $this->store->avatarParams = ['{"avatarWidth":"300","avatarHeight":"200","thumbWidth":"50"}', ''];
        $new = $this->fields($config, $this->image(400, 400))['avatar'];

        $this->assertNotSame($old, $new);
        $this->assertSame([200, 200], array_slice(getimagesize("$this->dir/$new"), 0, 2));
        $this->assertSame([50, 50], array_slice(getimagesize("$this->dir/tn$new"), 0, 2));
    }

    public function testSmallPhotoIsNotEnlarged(): void
    {
        $file = $this->fields(['avatar_mode' => 'ldap'], $this->image(60, 40))['avatar'];
        $this->assertSame([60, 40], array_slice(getimagesize("$this->dir/$file"), 0, 2));
        $this->assertSame([60, 40], array_slice(getimagesize("$this->dir/tn$file"), 0, 2));
    }

    public function testInvalidPhotoIsRefusedAndKeepsOldOne(): void
    {
        $config = ['avatar_mode' => 'ldap'];
        $old = $this->fields($config, $this->image(10, 10))['avatar'];
        try {
            $this->fields($config, '<?php echo 1;');
            $this->fail('geen fout');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('geen geldige afbeelding', $e->getMessage());
        }
        $this->assertSame([$old, "tn$old"], $this->files());
    }

    public function testBadPhotoGivesWarningAndProfileIsStillUpdated(): void
    {
        $store = new FakeStore();
        $store->columns = ['avatar', 'cb_afdeling'];
        $log = [];
        $entry = FakeDirectory::entry('jan', '512', ['department' => [0 => 'ICT'], 'thumbnailphoto' => [0 => 'kapot']]);
        $config = [
            'sources' => [['dn' => 'OU=a']], 'field_map' => ['cb_afdeling' => 'department'],
            'avatar_mode' => 'ldap', 'avatar_dir' => $this->dir,
        ];
        $code = (new Sync(new FakeDirectory(['OU=a' => [$entry]]), $store, $config, function (string $m) use (&$log): void { $log[] = $m; }))->run();

        $this->assertSame(0, $code);
        $this->assertSame(['cb_afdeling' => 'ICT'], $store->profiles[1]);
        $this->assertStringStartsWith('Waarschuwing: avatar van jan', implode("\n", preg_grep('/avatar/', $log)));
    }

    public function testDeletedUserLosesLdapPhoto(): void
    {
        $store = new FakeStore();
        $store->columns = ['avatar'];
        $store->users['weg'] = ['id' => 7, 'active' => true, 'name' => 'w', 'email' => 'w'];
        file_put_contents("$this->dir/ldap_7_abc.jpg", 'x');
        file_put_contents("$this->dir/tnldap_7_abc.jpg", 'x');
        $config = [
            'sources' => [['dn' => 'OU=a']], 'deleted_sources' => [['dn' => 'OU=del']],
            'avatar_mode' => 'ldap', 'avatar_dir' => $this->dir,
        ];
        $dir = ['OU=a' => [FakeDirectory::entry('jan', '512', ['thumbnailphoto' => [0 => $this->image(5, 5)]])], 'OU=del' => [FakeDirectory::entry('weg')]];
        (new Sync(new FakeDirectory($dir), $store, $config, fn() => null))->run();
        $this->assertSame([], glob("$this->dir/*ldap_7_*"));
    }
}
