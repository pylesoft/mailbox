<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Pyle\Mailbox\DTOs\AttachmentDto;
use Pyle\Mailbox\Models\MailboxAttachment;
use Pyle\Mailbox\Models\MailboxMessage;
use Pyle\Mailbox\Services\Persistence\MessageSyncService;

require_once __DIR__.'/Support/MessagePersistenceTestSupport.php';

afterEach(function (): void {
    Mockery::close();
});

it('syncs and upserts mailbox messages and attachments using canonical keys', function (): void {
    $mailbox = createTestMailbox(
        connectionName: 'Sync Connection',
        emailAddress: 'sync@example.com',
        displayName: 'Sync Mailbox',
    );

    $firstMessage = testMailboxMessageDto(
        id: 'provider-message-1',
        internetMessageId: '<internet-1@example.com>',
        parentFolderId: 'inbox',
    );

    $secondMessage = testMailboxMessageDto(
        id: 'provider-message-2',
        internetMessageId: '<internet-1@example.com>',
        parentFolderId: 'archive-folder',
    );

    $attachment = fn (int $size) => new AttachmentDto(
        id: 'attachment-1',
        name: 'invoice.pdf',
        contentType: 'application/pdf',
        size: $size,
        isInline: false,
        contentId: null,
    );

    $resourceFirst = new TestMailboxResource(
        query: new TestMessageQueryBuilder(collect([$firstMessage])),
        messages: [
            'provider-message-1' => new TestMessageResource(
                dto: $firstMessage,
                attachments: collect([$attachment(1024)]),
                streams: ['attachment-1' => 'first-binary-content'],
            ),
        ],
    );

    $resourceSecond = new TestMailboxResource(
        query: new TestMessageQueryBuilder(collect([$secondMessage])),
        messages: [
            'provider-message-2' => new TestMessageResource(
                dto: $secondMessage,
                attachments: collect([$attachment(2048)]),
                streams: ['attachment-1' => 'second-binary-content'],
            ),
        ],
    );

    expectMailboxFacadeForMailbox($mailbox, $resourceFirst, $resourceSecond);

    $service = new MessageSyncService;

    $firstPersisted = $service->syncMailbox($mailbox, [
        'folder_reference' => 'wk:inbox',
        'filters' => ['limit' => 25],
    ]);

    expect($firstPersisted)->toHaveCount(1);
    expect(MailboxMessage::query()->count())->toBe(1);
    expect(MailboxAttachment::query()->count())->toBe(1);

    $secondPersisted = $service->syncMailbox($mailbox, [
        'folder_reference' => 'wk:inbox',
        'filters' => ['limit' => 25],
    ]);

    expect($secondPersisted)->toHaveCount(1);
    expect(MailboxMessage::query()->count())->toBe(1);
    expect(MailboxAttachment::query()->count())->toBe(1);

    $storedMessage = MailboxMessage::query()->first();
    expect($storedMessage)->not->toBeNull()
        ->and($storedMessage?->provider_message_id)->toBe('provider-message-2')
        ->and($storedMessage?->canonical_message_key)->toBe('internet:<internet-1@example.com>')
        ->and($storedMessage?->parent_folder_id)->toBe('archive-folder');

    $storedAttachment = MailboxAttachment::query()->first();
    expect($storedAttachment)->not->toBeNull()
        ->and($storedAttachment?->provider_attachment_id)->toBe('attachment-1')
        ->and($storedAttachment?->content_bytes)->toBe(base64_encode('second-binary-content'));

    expect($mailbox->fresh()?->last_synced_at)->not->toBeNull();
});

it('loads persisted attachments only when requested by the caller', function (string $method, array $options, bool $loadAttachments): void {
    $mailbox = createTestMailbox('Result loading', 'loading@example.com', 'Loading Mailbox');
    $message = testMailboxMessageDto('loading', null, 'inbox');
    $resource = new TrackingMailboxResource(new TestMessageQueryBuilder(collect([$message])), [
        'loading' => new TestMessageResource(
            $message,
            collect([new AttachmentDto('file', 'invoice.pdf', 'application/pdf', 4, false, null)]),
            ['file' => 'data'],
        ),
    ]);
    expectMailboxFacadeForMailbox($mailbox, $resource);

    $result = (new MessageSyncService)->{$method}($mailbox, $options);
    $stored = ($result instanceof Collection ? $result : $result->messages)->sole();

    expect($stored->relationLoaded('attachments'))->toBe($loadAttachments)
        ->and(array_key_exists('attachments', $stored->toArray()))->toBe($loadAttachments)
        ->and($resource->messageCalls)->toBe(1);
    $stored->loadMissing('attachments');
    expect($stored->attachments->sole()->content_bytes)->toBe(base64_encode('data'));
})->with(['syncMailbox', 'syncMailboxResult'])->with([
    'default loading' => [[], true],
    'explicit loading' => [['load_attachments' => true], true],
    'unloaded result' => [['load_attachments' => false], false],
]);

it('does not resolve message resources for messages without attachments', function (): void {
    $mailbox = createTestMailbox(
        connectionName: 'No Attachment Connection',
        emailAddress: 'no-attachments@example.com',
        displayName: 'No Attachments Mailbox',
    );

    $message = testMailboxMessageDto(
        id: 'provider-message-no-attachments',
        internetMessageId: '<internet-no-attachments@example.com>',
        parentFolderId: 'inbox',
        hasAttachments: false,
    );

    $resource = new TrackingMailboxResource(
        query: new TestMessageQueryBuilder(collect([$message])),
        messages: [],
    );

    expectMailboxFacadeForMailbox($mailbox, $resource);

    $service = new MessageSyncService;
    $persisted = $service->syncMailbox($mailbox, [
        'filters' => ['limit' => 10],
    ]);

    expect($persisted)->toHaveCount(1);
    expect($resource->messageCalls)->toBe(0);
});

it('does not resolve message resources for attachment rules when message has no attachments', function (): void {
    $mailbox = createTestMailbox(
        connectionName: 'Attachment Rule No Metadata Connection',
        emailAddress: 'attachment-rule-no-metadata@example.com',
        displayName: 'Attachment Rule No Metadata Mailbox',
    );

    $message = testMailboxMessageDto(
        id: 'provider-message-attachment-rule',
        internetMessageId: '<internet-attachment-rule@example.com>',
        parentFolderId: 'inbox',
        hasAttachments: false,
    );

    $resource = new TrackingMailboxResource(
        query: new TestMessageQueryBuilder(collect([$message])),
        messages: [
            'provider-message-attachment-rule' => new TestMessageResource(
                dto: $message,
                attachments: collect(),
                streams: [],
            ),
        ],
    );

    expectMailboxFacadeForMailbox($mailbox, $resource);

    $service = new MessageSyncService;
    $persisted = $service->syncMailbox($mailbox, [
        'rule_tree' => [
            'operator' => 'AND',
            'conditions' => [
                ['field' => 'attachmentName', 'operator' => 'contains', 'value' => 'invoice'],
            ],
        ],
        'filters' => ['limit' => 10],
    ]);

    expect($persisted)->toHaveCount(0);
    expect($resource->messageCalls)->toBe(0);
});

it('applies non-pushed rule-tree conditions after provider fetch', function (): void {
    $mailbox = createTestMailbox(
        connectionName: 'Local Rule Tree Matcher Connection',
        emailAddress: 'local-rule-tree-matcher@example.com',
        displayName: 'Local Rule Tree Matcher Mailbox',
    );

    $matchingMessage = testMailboxMessageDto(
        id: 'provider-message-biyork',
        internetMessageId: '<internet-biyork@example.com>',
        parentFolderId: 'inbox',
        hasAttachments: false,
        fromAddress: 'ap@biyorkcanada.com',
    );

    $nonMatchingMessage = testMailboxMessageDto(
        id: 'provider-message-other',
        internetMessageId: '<internet-other@example.com>',
        parentFolderId: 'inbox',
        hasAttachments: false,
        fromAddress: 'ap@example.com',
    );

    $resource = new TestMailboxResource(
        query: new TestMessageQueryBuilder(collect([$matchingMessage, $nonMatchingMessage])),
        messages: [],
    );

    expectMailboxFacadeForMailbox($mailbox, $resource);

    $service = new MessageSyncService;
    $persisted = $service->syncMailbox($mailbox, [
        'rule_tree' => [
            'operator' => 'AND',
            'conditions' => [
                ['field' => 'from.address', 'operator' => 'ends_with', 'value' => '@biyorkcanada.com'],
            ],
        ],
        'filters' => ['limit' => 10],
    ]);

    expect($persisted)->toHaveCount(1)
        ->and($persisted->first()?->provider_message_id)->toBe('provider-message-biyork')
        ->and(MailboxMessage::query()->pluck('provider_message_id')->all())->toBe(['provider-message-biyork']);
});

it('requires an explicit mailbox connection driver when syncing', function (): void {
    $mailbox = createTestMailbox(
        connectionName: 'Missing Driver Connection',
        emailAddress: 'missing-driver@example.com',
        displayName: 'Missing Driver Mailbox',
        driver: '',
    );

    $service = new MessageSyncService;

    expect(fn (): Collection => $service->syncMailbox($mailbox, [
        'filters' => ['limit' => 10],
    ]))->toThrow(RuntimeException::class, 'Mailbox connection driver is required.');
});
