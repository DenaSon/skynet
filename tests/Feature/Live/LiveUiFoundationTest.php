<?php

declare(strict_types=1);

it('defines the scoped UI primitives without leaking selectors outside DenaGate Live', function (): void {
    $css = file_get_contents(resource_path('css/app.css'));

    expect($css)->toBeString()
        ->toContain('@theme {')
        ->toContain('@layer components {')
        ->toContain('--color-dg-primary: #14b8a6')
        ->toContain('--color-dg-action: #087f73');

    preg_match_all('/^\\s*\\.denagate-live \\.(dg-[a-z-]+) \\{/m', $css, $matches);

    expect($matches[1])->toBe([
        'dg-card',
        'dg-plan-card',
        'dg-card-accent',
        'dg-stat',
        'dg-btn-primary',
        'dg-btn-secondary',
        'dg-field',
        'dg-status',
        'dg-heading',
        'dg-empty',
        'dg-nav-item',
    ]);

    // Scoped centered metrics need higher specificity than the shared .dg-stat rule.
    expect($css)->toContain('.denagate-live .dg-stat.text-center {')
        ->toContain('font-size: 1.5rem;')
        ->toContain('@media (min-width: 40rem)')
        ->toContain('font-size: 1.875rem;');

    $layer = explode('@layer components {', $css, 2)[1];
    $layer = explode("\n}\n\n@media", $layer, 2)[0];

    preg_match_all('/^\\s*(\\.[^\\n{]+)\\s*\\{/m', $layer, $selectors);

    foreach ($selectors[1] as $selector) {
        expect(trim($selector))->toStartWith('.denagate-live ');
    }
});

it('provides accessible form and navigation states without changing the existing Live runtime or standalone entry', function (): void {
    $css = file_get_contents(resource_path('css/app.css'));
    $layout = file_get_contents(resource_path('views/live/layout.blade.php'));
    $entry = file_get_contents(resource_path('views/live/entry.blade.php'));

    expect($css)->toContain('min-height: 44px')
        ->toContain(':focus-visible')
        ->toContain(':disabled')
        ->toContain('[aria-disabled="true"]')
        ->toContain('[aria-invalid="true"]')
        ->toContain('[aria-current="page"]')
        ->toContain('[data-tone="success"]')
        ->toContain('[data-tone="warning"]')
        ->toContain('[data-tone="danger"]')
        ->toContain('@media (prefers-reduced-motion: reduce)')
        ->and($layout)->toContain('denagate-live')
        ->toContain("@vite(['resources/css/app.css', 'resources/js/live.js'])")
        ->toContain('@livewireScriptConfig')
        ->and($entry)->toContain('id="telegram-login"')
        ->not->toContain('@vite(');
});

it('uses the premium light visual tokens consistently across the shell and standalone entry', function (): void {
    $css = file_get_contents(resource_path('css/app.css'));
    $layout = file_get_contents(resource_path('views/live/layout.blade.php'));
    $shell = file_get_contents(resource_path('views/components/live/shell.blade.php'));
    $entry = file_get_contents(resource_path('views/live/entry.blade.php'));

    expect($css)->toContain('--color-dg-canvas: #f5f5f7')
        ->toContain('--color-dg-ink: #0b1220')
        ->toContain('--color-dg-muted: #64748b')
        ->toContain('--color-dg-border: #e2e5e9')
        ->toContain('border-radius: 1.375rem;')
        ->toContain('box-shadow: 0 3px 12px rgb(11 18 32 / 4%);')
        ->not->toContain('linear-gradient(')
        ->and($layout)->toContain('name="theme-color" content="#F5F5F7"')
        ->toContain('bg-[#F5F5F7] text-[#0B1220]')
        ->and($shell)->toContain('bg-[#F5F5F7]')
        ->and($entry)->toContain('name="theme-color" content="#F5F5F7"')
        ->toContain('background: #F5F5F7; color: #0B1220;');
});
