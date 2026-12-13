<?php

declare(strict_types=1);

describe('static pages', function (): void {
    it('renders the community standards page', function (): void {
        $this->get('/community-standards')->assertOk();
    });

    it('renders the content guidelines page', function (): void {
        $this->get('/content-guidelines')->assertOk();
    });

    it('renders the contact page', function (): void {
        $this->get('/contact')->assertOk();
    });

    it('renders the privacy policy page', function (): void {
        $this->get('/privacy-policy')->assertOk();
    });

    it('renders the SPTBot privacy policy page', function (): void {
        $this->get('/sptbot-privacy-policy')->assertOk();
    });

    it('renders the terms of service page', function (): void {
        $this->get('/terms-of-service')->assertOk();
    });

    it('renders the DMCA page', function (): void {
        $this->get('/dmca')->assertOk();
    });

    it('renders the installer page', function (): void {
        $this->get('/installer')->assertOk();
    });

    it('links the installer download for the visitor\'s platform', function (string $userAgent, string $url): void {
        $this->withHeader('User-Agent', $userAgent)
            ->get('/installer')
            ->assertSee('href="'.$url.'"', false);
    })->with([
        'Linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'https://patcher.sp-tushonka.com/SPTInstaller'],
        'Ubuntu' => ['Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'https://patcher.sp-tushonka.com/SPTInstaller'],
        'Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'https://patcher.sp-tushonka.com/SPTInstaller.exe'],
        'Android' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'https://patcher.sp-tushonka.com/SPTInstaller.exe'],
        'macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'https://patcher.sp-tushonka.com/SPTInstaller.exe'],
        'no user agent' => ['', 'https://patcher.sp-tushonka.com/SPTInstaller.exe'],
    ]);

    it('renders the developers API page', function (): void {
        $this->get('/developers')->assertOk();
    });

    it('renders the banned user page', function (): void {
        $this->get('/user-banned')->assertOk();
    });

    it('publishes the warning ladder', function (): void {
        $this->get('/community-standards')
            ->assertSee('2 active warnings: 7-day ban')
            ->assertSee('3 active warnings: 30-day ban')
            ->assertSee('4 active warnings: permanent ban')
            ->assertDontSee('Temporary Restrictions');
    });

    it('publishes how long warnings are kept', function (): void {
        $this->get('/privacy-policy')
            ->assertSee('A warning counts toward automatic bans for 2 years');
    });

    it('discloses Discord threads on mod pages', function (): void {
        $this->get('/privacy-policy')
            ->assertSee('Discord threads on mod pages');
    });
});
