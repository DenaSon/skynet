<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * Execute the actual POSIX script with a disposable fake kernel and systemd.
 * Never call the host ip or systemctl or write /etc in CI.
 */
function fip03ScriptFixture(callable $test): void
{
    $dir = sys_get_temp_dir().'/fip03-'.bin2hex(random_bytes(8));
    File::makeDirectory($dir.'/units', 0700, true);
    File::makeDirectory($dir.'/bin', 0700, true);
    File::makeDirectory($dir.'/runtime', 0700, true);
    try {
        File::put($dir.'/os-release', "ID=ubuntu\n");
        File::put($dir.'/addresses', "2: ens3 inet 9.9.9.9/24 scope global ens3\n");
        File::put($dir.'/routes', "default via 9.9.9.1 dev ens3\n");
        $original = File::get(base_path('resources/scripts/fip03-guest-ipv4.sh'));
        $script = str_replace(
            ['/usr/sbin/ip', '/etc/systemd/system', '/run/systemd/system', '/etc/os-release'],
            [$dir.'/bin/ip', $dir.'/units', $dir.'/runtime', $dir.'/os-release'],
            $original,
        );
        File::put($dir.'/script', $script);
        $bin = [
            'id' => "#!/bin/sh\nprintf '0\\n'\n",
            'stat' => <<<'SH'
#!/bin/sh
printf '0:%s\n' "$(/usr/bin/stat -c '%a' "$3")"
SH,
            'ip' => <<<'SH'
#!/bin/sh
set -eu
case "$*" in
    '-o -4 address show') cat "$FIXTURE/addresses" ;;
    '-4 route show default') cat "$FIXTURE/routes" ;;
    '-4 address add '*)
        [ "$5" = dev ] && [ "$7" = noprefixroute ]
        ! grep -Fq " $4 " "$FIXTURE/addresses"
        printf '2: %s inet %s scope global %s\n' "$6" "$4" "$6" >> "$FIXTURE/addresses"
        ;;
    '-4 address del '*)
        awk -v target="$4" '$4 != target' "$FIXTURE/addresses" > "$FIXTURE/next"
        mv "$FIXTURE/next" "$FIXTURE/addresses"
        ;;
    *) exit 99 ;;
esac
SH,
            'systemctl' => <<<'SH'
#!/bin/sh
set -eu
cmd=$1
shift
case "$cmd" in
    show)
        unit="$FIXTURE/units/$4"
        case "$2" in
            FragmentPath) [ ! -f "$unit" ] || printf '%s\n' "$unit" ;;
            LoadState) if [ -f "$unit" ]; then echo loaded; else echo not-found; fi ;;
            DropInPaths) : ;;
            *) exit 99 ;;
        esac
        ;;
    daemon-reload) : ;;
    enable) touch "$FIXTURE/$1.enabled" ;;
    start)
        [ ! -f "$FIXTURE/fail-start" ] || exit 1
        command=$(sed -n 's/^ExecStart=//p' "$FIXTURE/units/$1")
        sh -c "$command"
        touch "$FIXTURE/$1.active"
        ;;
    is-enabled) [ -f "$FIXTURE/$2.enabled" ] ;;
    is-active) [ -f "$FIXTURE/$2.active" ] ;;
    disable)
        [ "$1" != --now ] || shift
        rm -f "$FIXTURE/$1.enabled" "$FIXTURE/$1.active"
        ;;
    *) exit 99 ;;
esac
SH,
        ];
        foreach ($bin as $name => $content) {
            File::put($dir.'/bin/'.$name, $content);
            chmod($dir.'/bin/'.$name, 0700);
        }
        $test($dir, static function (string $mode, int $id, string $address) use ($dir): Process {
            $process = new Process(['sh', $dir.'/script', $mode, (string) $id, '9.9.9.9', $address],
                $dir, ['PATH' => $dir.'/bin:'.getenv('PATH'), 'FIXTURE' => $dir]);
            $process->setTimeout(5);
            $process->run();

            return $process;
        });
    } finally {
        File::deleteDirectory($dir);
    }
}

it('keeps the fixed guest script POSIX valid and does not change native networking or reboot', function (): void {
    $path = base_path('resources/scripts/fip03-guest-ipv4.sh');
    (new Process(['sh', '-n', $path]))->mustRun();
    expect(File::get($path))->toContain('noprefixroute', 'WantedBy=multi-user.target', 'verify_primary')
        ->not->toContain('netplan apply', 'ip route add', 'ip route replace', 'systemctl restart', 'reboot');
});

it('adds independent persistent addresses, replays as a no-op and removes only its own address', function (): void {
    fip03ScriptFixture(function (string $dir, callable $run): void {
        $primary = File::get($dir.'/addresses');
        $route = File::get($dir.'/routes');
        expect(trim($run('inspect', 81, '8.8.8.8')->getOutput()))->toBe('absent|ens3|ubuntu');
        expect(trim($run('configure', 81, '8.8.8.8')->getOutput()))->toBe('managed|ens3|ubuntu');
        expect(trim($run('configure', 82, '1.1.1.1')->getOutput()))->toBe('managed|ens3|ubuntu');
        $both = File::get($dir.'/addresses');
        expect(trim($run('configure', 81, '8.8.8.8')->getOutput()))->toBe('managed|ens3|ubuntu')
            ->and(File::get($dir.'/addresses'))->toBe($both)
            ->and(File::get($dir.'/units/denagate-floating-81.service'))->toContain('8.8.8.8/32 dev ens3 noprefixroute')
            ->and(File::get($dir.'/routes'))->toBe($route);
        expect(trim($run('remove', 81, '8.8.8.8')->getOutput()))->toBe('absent|ens3|ubuntu')
            ->and(File::get($dir.'/addresses'))->toBe($primary."2: ens3 inet 1.1.1.1/32 scope global ens3\n")
            ->and(File::exists($dir.'/units/denagate-floating-82.service'))->toBeTrue();
    });
});

it('refuses foreign addresses and rolls back only new artifacts on a failed start', function (): void {
    fip03ScriptFixture(function (string $dir, callable $run): void {
        File::append($dir.'/addresses', "2: ens3 inet 8.8.8.8/32 scope global ens3\n");
        $before = File::get($dir.'/addresses');
        expect(trim($run('inspect', 81, '8.8.8.8')->getOutput()))->toBe('foreign|ens3|ubuntu')
            ->and($run('configure', 81, '8.8.8.8')->isSuccessful())->toBeFalse()
            ->and($run('remove', 81, '8.8.8.8')->isSuccessful())->toBeFalse()
            ->and(File::get($dir.'/addresses'))->toBe($before);
        File::put($dir.'/fail-start', '');
        expect($run('configure', 82, '1.1.1.1')->isSuccessful())->toBeFalse()
            ->and(File::exists($dir.'/units/denagate-floating-82.service'))->toBeFalse()
            ->and(File::get($dir.'/addresses'))->toBe($before);
    });
});
