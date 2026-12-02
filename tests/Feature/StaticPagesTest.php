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
});
