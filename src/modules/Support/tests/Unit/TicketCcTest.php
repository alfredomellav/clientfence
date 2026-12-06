<?php

declare(strict_types=1);

use ClientFence\InformationException;
use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Email\Entity\EmailTemplate;
use ClientFence\Mod\Email\Service as EmailService;
use ClientFence\Mod\Support\Entity\SupportTicket;
use ClientFence\Mod\Support\TicketCc;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;

beforeEach(function (): void {
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->db->executeStatement('CREATE TABLE support_ticket_cc (ticket_id INTEGER, email TEXT, created_at TEXT NOT NULL, PRIMARY KEY (ticket_id, email))');
    $this->di = container();
    $this->di['em']->allows('getConnection')->andReturn($this->db);
});

test('saving ticket CCs replaces the list atomically and logs each successful edit', function (string|array $input, array $expected, ?string $error, ?int $clientId = 3): void {
    $db = $this->db;
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT)');
    $db->insert('client', ['id' => 3, 'email' => 'Owner@example.test']);
    $db->executeStatement('CREATE TABLE support_ticket (id INTEGER PRIMARY KEY, client_id INTEGER, author_email TEXT)');
    $db->insert('support_ticket', ['id' => 7, 'client_id' => $clientId, 'author_email' => 'author@example.test']);
    $db->executeStatement('CREATE TABLE admin (email TEXT)');
    $db->insert('admin', ['email' => ' Staff@Example.Test ']);
    $db->executeStatement('CREATE TABLE support_helpdesk (id INTEGER PRIMARY KEY, email TEXT)');
    $db->executeStatement('CREATE TABLE support_helpdesk_mail (helpdesk_id INTEGER PRIMARY KEY, host TEXT, username TEXT, enabled INTEGER)');
    $db->insert('support_helpdesk_mail', ['helpdesk_id' => 1, 'host' => 'mail.example.test', 'username' => 'desk@example.test', 'enabled' => 1]);
    $db->insert('support_ticket_cc', ['ticket_id' => 7, 'email' => 'old@example.test', 'created_at' => '2026-01-01 00:00:00']);
    $ticket = createEntity(SupportTicket::class, ['id' => 7, 'client_id' => $clientId]);
    $logger = Mockery::mock();
    $logger->shouldReceive('info')->times($error === null ? 1 : 0);
    $this->di['logger'] = $logger;

    $save = fn () => TicketCc::save($this->di, $ticket, $input);
    if ($error === null) {
        expect($save())->toBe($expected);
    } else {
        expect($save)->toThrow(InformationException::class, $error);
        $expected = ['old@example.test'];
    }
    expect(TicketCc::list($this->di, 7))->toBe($expected);
})->with([
    'mixed separators and case' => [" B@example.test; A@example.test,\nb@example.test a@example.test ", ['a@example.test', 'b@example.test'], null],
    'array of addresses' => [[' A@Example.Test ', 'a@example.test'], ['a@example.test'], null],
    'empty clears the list' => ['', [], null],
    'invalid address' => ['ok@example.test, invalid', [], 'valid CC email'],
    'over the limit' => [array_map(fn (int $i): string => "user{$i}@example.test", range(1, 21)), [], 'at most 20'],
    'owner' => ['OWNER@example.test', [], 'ticket owner'],
    'mail loop' => ['DESK@example.test', [], 'belongs to the help desk or a staff member'],
    'staff address' => ['staff@example.test', [], 'belongs to the help desk or a staff member'],
    'guest ticket' => ['cc@example.test', [], 'CC recipients can only be added to client tickets.', null],
]);

test('ticket emails copy each eligible recipient once with the same mail and history', function (string $code, bool $guest, array $expected): void {
    $di = $this->di;
    $db = $this->db;
    foreach (['owner@example.test', 'contact@example.test', 'cc@example.test'] as $address) {
        $db->insert('support_ticket_cc', ['ticket_id' => 7, 'email' => $address, 'created_at' => '2026-01-01 00:00:00']);
    }
    // Our own addresses (MailImport::ownAddresses()) never get a copy: a staff address on the list is skipped.
    $db->executeStatement('CREATE TABLE admin (id INTEGER PRIMARY KEY, email TEXT)');
    $db->executeStatement('CREATE TABLE support_helpdesk (id INTEGER PRIMARY KEY, email TEXT)');
    $db->executeStatement('CREATE TABLE support_helpdesk_mail (helpdesk_id INTEGER PRIMARY KEY, username TEXT)');
    $db->insert('admin', ['email' => 'staff@example.test']);
    $db->insert('support_ticket_cc', ['ticket_id' => 7, 'email' => 'staff@example.test', 'created_at' => '2026-01-01 00:00:00']);
    $db->executeStatement('CREATE TABLE client_contact (id INTEGER PRIMARY KEY, client_id INTEGER, email TEXT, first_name TEXT, last_name TEXT, emails TEXT)');
    $db->insert('client_contact', ['client_id' => 3, 'email' => 'Contact@example.test', 'first_name' => 'Jo', 'last_name' => '', 'emails' => 'support']);
    $template = (new EmailTemplate($code, 1))->setIsCustom(true)->setSubject('Subject')->setContent('Body');
    $di['em']->getRepository(EmailTemplate::class)->allows('findOneByActionCode')->andReturn($template);
    $system = Mockery::mock();
    $system->allows('getParamValue')->andReturn('support@example.test');
    $system->allows('renderEmailSubjectString')->andReturn('Subject');
    $system->allows('renderEmailTplString')->andReturn('Body');
    $client = Mockery::mock();
    $client->allows('get')->andReturn(createEntity(Client::class));
    $client->allows('toApiArray')->andReturn(['id' => 3, 'email' => 'Owner@example.test', 'first_name' => 'Pat', 'last_name' => 'Smith']);
    $di['mod_service'] = $di->protect(moduleService(['system' => $system, 'client' => $client]));
    $mail = Mockery::mock(EmailService::class)->makePartial();
    $mail->allows('setVars')->andReturn(true);
    $messages = [];
    $attachment = ['name' => 'ticket.txt', 'content' => 'text'];
    $mail->allows('sendMail')->andReturnUsing(function (...$args) use (&$messages): bool {
        $messages[] = [$args[0], $args[1], $args[2], $args[3], $args[6], $args[10], $args[11]];

        return true;
    });
    $mail->setDi($di);
    $to = $guest ? ['to' => 'Owner@example.test'] : ['to_client' => 3];
    $mail->sendTemplate($to + ['code' => $code, 'ticket' => ['id' => 7], 'reply_to' => 'desk@example.test', 'attachment' => $attachment]);

    expect($messages)->toBe(array_map(fn (string $address): array => [$address, 'support@example.test', 'Subject', 'Body', $guest ? null : 3, $attachment, 'desk@example.test'], $expected));
})->with([
    'client staff reply' => ['mod_support_ticket_staff_reply', false, ['Owner@example.test', 'Contact@example.test', 'cc@example.test']],
    'guest staff reply' => ['mod_support_ticket_staff_reply', true, ['Owner@example.test']],
    'client reply notice' => ['mod_staff_ticket_reply', true, ['Owner@example.test']],
    'staff close' => ['mod_support_ticket_staff_close', false, ['Owner@example.test', 'Contact@example.test']],
]);
