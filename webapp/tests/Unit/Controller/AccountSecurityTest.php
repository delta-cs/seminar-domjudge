<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\DataFixtures\Test\EnableSelfregisterFixture;
use App\Entity\User;
use App\Tests\Unit\BaseTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The trap for registration bots (#92) and a forgotten password (#95).
 * In the tests, sending email is "set up" with the null transport (MAILER_DSN in .env.test).
 */
class AccountSecurityTest extends BaseTestCase
{
    protected array $roles = [];

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function demoUser(): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['username' => 'demo']);
    }

    public function testABotFillingTheHiddenFieldRegistersNothing(): void
    {
        $this->loadFixture(EnableSelfregisterFixture::class);
        $users = $this->em()->getRepository(User::class)->count([]);

        $crawler = $this->client->request('GET', '/register');
        self::assertSelectorExists('.visually-hidden input[name="user_registration[website]"]');
        $form = $crawler->selectButton('Register')->form();
        $form['user_registration[username]'] = 'spambot';
        $form['user_registration[website]'] = 'https://spam.example.com';
        $this->client->submit($form);

        // It looks like it worked...
        self::assertResponseRedirects('/login');
        // ...but there is no new account.
        $this->em()->clear();
        self::assertSame($users, $this->em()->getRepository(User::class)->count([]));
        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['username' => 'spambot']));
    }

    public function testTheLoginPageOffersAResetWhenEmailIsSetUp(): void
    {
        $this->client->request('GET', '/login');
        self::assertSelectorExists('a[href="/forgot-password"]');
    }

    private function askForLink(string $login): void
    {
        $crawler = $this->client->request('GET', '/forgot-password');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Send the link')->form();
        $form['form[login]'] = $login;
        $this->client->submit($form);
        self::assertResponseRedirects('/login');
    }

    public function testAForgottenPasswordIsResetWithTheEmailedLink(): void
    {
        $this->demoUser()->setEmail('demo@example.com');
        $this->em()->flush();

        $this->askForLink('demo');
        self::assertEmailCount(1);
        /** @var Email $email */
        $email = self::getMailerMessage();
        self::assertSame('demo@example.com', $email->getTo()[0]->getAddress());
        self::assertMatchesRegularExpression('#http://localhost/reset-password/[A-Za-z0-9_-]{40,}#', $email->getTextBody());
        preg_match('#http://localhost(/reset-password/[A-Za-z0-9_-]+)#', $email->getTextBody(), $match);
        $link = $match[1];

        // Only the token's hash is stored.
        $this->em()->clear();
        self::assertSame(hash('sha256', substr($link, strlen('/reset-password/'))),
            $this->demoUser()->getPasswordResetTokenHash());

        // Opening the link moves the token out of the address.
        $this->client->request('GET', $link);
        self::assertResponseRedirects('/reset-password');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'demo');

        $form = $crawler->selectButton('Set the new password')->form();
        $form['form[plainPassword][first]'] = 'a-brand-new-password';
        $form['form[plainPassword][second]'] = 'a-brand-new-password';
        $this->client->submit($form);
        self::assertResponseRedirects('/login');

        $this->em()->clear();
        $user = $this->demoUser();
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($user, 'a-brand-new-password'));
        self::assertNull($user->getPasswordResetTokenHash());

        // The link works once.
        $this->client->request('GET', $link);
        $this->client->followRedirect();
        self::assertResponseRedirects('/forgot-password');
    }

    public function testTheAnswerDoesNotTellWhetherTheAccountExists(): void
    {
        $this->askForLink('nobody-has-this-name');
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'If an account with an email address matches');
    }

    public function testAnExpiredLinkDoesNotWork(): void
    {
        $this->demoUser()->setEmail('demo@example.com')->setPasswordReset(hash('sha256', 'expiredtoken'), 1000);
        $this->em()->flush();

        $this->client->request('GET', '/reset-password/expiredtoken');
        $this->client->followRedirect();
        self::assertResponseRedirects('/forgot-password');
    }
}
