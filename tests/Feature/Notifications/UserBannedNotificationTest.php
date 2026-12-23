<?php

declare(strict_types=1);

use App\Models\Ban;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\UserBannedNotification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

describe('Notification Delivery', function (): void {
    it('always sends notification via database channel', function (): void {
        $user = User::factory()->create();
        $ban = Ban::query()->create([
            'bannable_type' => User::class,
            'bannable_id' => $user->id,
            'comment' => 'Test ban',
            'expired_at' => now()->addDay(),
        ]);

        $notification = new UserBannedNotification($ban);
        $channels = $notification->via($user);

        expect($channels)->toContain('database');
    });

    it('always sends notification via mail channel regardless of user preferences', function (): void {
        $user = User::factory()->create([
            'email_comment_notifications_enabled' => false,
            'email_chat_notifications_enabled' => false,
        ]);
        $ban = Ban::query()->create([
            'bannable_type' => User::class,
            'bannable_id' => $user->id,
            'comment' => 'Test ban',
            'expired_at' => now()->addDay(),
        ]);

        $notification = new UserBannedNotification($ban);
        $channels = $notification->via($user);

        expect($channels)->toContain('mail')
            ->and($channels)->toContain('database');
    });
});

describe('Mail Message Content', function (): void {
    it('creates correct mail message for temporary ban', function (): void {
        $user = User::factory()->create();
        $expiredAt = now()->addDays(7);
        $ban = Ban::query()->create([
            'bannable_type' => User::class,
            'bannable_id' => $user->id,
            'comment' => 'Violated community guidelines',
            'expired_at' => $expiredAt,
        ]);

        $notification = new UserBannedNotification($ban);
        $mailMessage = $notification->toMail($user);

        expect($mailMessage->subject)->toBe('Your account has been suspended')
            ->and($mailMessage->greeting)->toBe('Your account has been suspended')
            ->and($mailMessage->introLines[0])->toContain('has been suspended')
            ->and($mailMessage->introLines[1])->toContain('Until')
            ->and($mailMessage->introLines[2])->toContain('Violated community guidelines')
            ->and($mailMessage->introLines)->toContain('Your access will be automatically restored when the suspension period ends.');
    });

    it('creates correct mail message for permanent ban', function (): void {
        $user = User::factory()->create();
        $ban = Ban::query()->create([
            'bannable_type' => User::class,
            'bannable_id' => $user->id,
            'comment' => 'Severe policy violation',
            'expired_at' => null,
        ]);

        $notification = new UserBannedNotification($ban);
        $mailMessage = $notification->toMail($user);

        expect($mailMessage->subject)->toBe('Your account has been suspended')
            ->and($mailMessage->introLines[1])->toContain('Permanent')
            ->and($mailMessage->introLines[2])->toContain('Severe policy violation')
            ->and($mailMessage->introLines)->toContain('This suspension is permanent. If you believe this was done in error, please contact us for assistance.');
    });

    it('creates correct mail message for ban without reason', function (): void {
        $user = User::factory()->create();
        $ban = Ban::query()->create([
            'bannable_type' => User::class,
            'bannable_id' => $user->id,
            'comment' => null,
            'expired_at' => now()->addDay(),
        ]);

        $notification = new UserBannedNotification($ban);
        $mailMessage = $notification->toMail($user);

        $reasonLines = array_filter($mailMessage->introLines, fn ($line): bool => str_contains($line, '**Reason:**'));

        expect($reasonLines)->toBeEmpty();
    });
});

describe('Changed Ban', function (): void {
    it('says the suspension changed', function (): void {
        $user = User::factory()->create();
        $ban = $user->ban(['comment' => 'Reduced after appeal', 'expired_at' => now()->addDays(3)]);

        $notification = UserBannedNotification::forChange($ban);
        $mailMessage = $notification->toMail($user);

        expect($mailMessage->subject)->toBe('Your suspension has changed')
            ->and($mailMessage->greeting)->toBe('Your suspension has changed')
            ->and($mailMessage->introLines[0])->toBe(sprintf('The suspension of your %s account has changed. It now has the following details:', config('app.name')))
            ->and($mailMessage->introLines[1])->toBe('**Duration:** Until '.now()->addDays(3)->format('F j, Y \a\t g:i A T'))
            ->and($mailMessage->introLines[2])->toBe('**Reason:** Reduced after appeal')
            ->and($notification->toArray($user)['changed'])->toBeTrue();
    });

    it('is titled as a change in the notification centre', function (bool $changed, string $title): void {
        $record = new DatabaseNotification(['data' => ['reason' => 'Spam', 'is_permanent' => false, 'changed' => $changed]]);

        expect(UserBannedNotification::presentDatabaseNotification($record)->headline[0]->text)->toBe($title);
    })->with([[true, 'Suspension changed'], [false, 'Account suspension']]);

    it('still sends a suspension that was queued before the flag existed', function (): void {
        $user = User::factory()->create();

        // Like unserialize(), this skips the constructor.
        $queued = new ReflectionClass(UserBannedNotification::class)->newInstanceWithoutConstructor();
        $queued->ban = $user->ban(['comment' => 'Spam']);

        expect($queued->toMail($user)->subject)->toBe('Your account has been suspended');
    });
});

describe('Database Notification Data', function (): void {
    it('creates correct database notification data for temporary ban', function (): void {
        $user = User::factory()->create();
        $expiredAt = now()->addDays(7);
        $ban = Ban::query()->create([
            'bannable_type' => User::class,
            'bannable_id' => $user->id,
            'comment' => 'Test reason',
            'expired_at' => $expiredAt,
        ]);

        $notification = new UserBannedNotification($ban);
        $data = $notification->toArray($user);

        expect($data['ban_id'])->toBe($ban->id)
            ->and($data['reason'])->toBe('Test reason')
            ->and($data['expired_at'])->toBe($expiredAt->toIso8601String())
            ->and($data['is_permanent'])->toBeFalse()
            ->and($data['created_at'])->toBe($ban->created_at->toIso8601String());
    });

    it('creates correct database notification data for permanent ban', function (): void {
        $user = User::factory()->create();
        $ban = Ban::query()->create([
            'bannable_type' => User::class,
            'bannable_id' => $user->id,
            'comment' => null,
            'expired_at' => null,
        ]);

        $notification = new UserBannedNotification($ban);
        $data = $notification->toArray($user);

        expect($data['ban_id'])->toBe($ban->id)
            ->and($data['reason'])->toBeNull()
            ->and($data['expired_at'])->toBeNull()
            ->and($data['is_permanent'])->toBeTrue();
    });
});

describe('BanAction Integration', function (): void {
    it('sends notification when user is banned with duration', function (): void {
        Notification::fake();

        $adminRole = UserRole::factory()->create(['name' => 'Staff']);
        $admin = User::factory()->create();
        $admin->assignRole($adminRole);

        $user = User::factory()->create();

        Livewire::actingAs($admin)
            ->test('user.ban-action', ['user' => $user])
            ->set('banDuration', '24_hours')
            ->set('reason', 'Testing ban notification')
            ->call('ban');

        Notification::assertSentTo(
            [$user],
            UserBannedNotification::class,
            fn ($notification): bool => $notification->ban->comment === 'Testing ban notification'
                && $notification->ban->expired_at !== null
        );
    });

    it('sends notification when user is banned permanently', function (): void {
        Notification::fake();

        $adminRole = UserRole::factory()->create(['name' => 'Staff']);
        $admin = User::factory()->create();
        $admin->assignRole($adminRole);

        $user = User::factory()->create();

        Livewire::actingAs($admin)
            ->test('user.ban-action', ['user' => $user])
            ->set('banDuration', 'permanent')
            ->set('reason', 'Rule violation')
            ->call('ban');

        Notification::assertSentTo(
            [$user],
            UserBannedNotification::class,
            fn ($notification): bool => $notification->ban->expired_at === null
        );
    });

    it('sends notification regardless of user email preferences', function (): void {
        Notification::fake();

        $adminRole = UserRole::factory()->create(['name' => 'Staff']);
        $admin = User::factory()->create();
        $admin->assignRole($adminRole);

        $user = User::factory()->create([
            'email_comment_notifications_enabled' => false,
            'email_chat_notifications_enabled' => false,
        ]);

        Livewire::actingAs($admin)
            ->test('user.ban-action', ['user' => $user])
            ->set('banDuration', '7_days')
            ->set('reason', 'Rule violation')
            ->call('ban');

        Notification::assertSentTo([$user], UserBannedNotification::class);
    });
});
