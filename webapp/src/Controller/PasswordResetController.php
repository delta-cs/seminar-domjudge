<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Utils\Utils;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A forgotten password (#95): a team asks for a link by email and sets a new password with it.
 *
 * The emailed token is random; only its SHA-256 hash is stored, it is valid for an hour and once.
 * Asking always gives the same answer, so the page does not tell whether an account exists, and is
 * rate limited per address and per account. Opening the link moves the token from the URL into the
 * session, so the page that sets the password (and anything it loads) never has it in its address.
 */
class PasswordResetController extends AbstractController
{
    final public const TOKEN_LIFETIME = 3600;
    private const SESSION_TOKEN = 'password_reset_token';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DOMJudgeService $dj,
        private readonly ConfigurationService $config,
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        private readonly UserPasswordHasherInterface $passwordHasher,
        #[Autowire(service: 'limiter.password_reset')]
        private readonly RateLimiterFactory $limiter,
        #[Autowire(env: 'MAILER_DSN')]
        private readonly string $mailerDsn,
        #[Autowire(env: 'MAILER_FROM')]
        private readonly string $mailerFrom,
        #[Autowire(param: 'min_password_length')]
        private readonly int $minimumPasswordLength,
    ) {}

    /** Whether email can be sent at all; otherwise there is no "Forgot your password?". */
    public static function emailEnabled(string $mailerDsn): bool
    {
        return $mailerDsn !== '' && $mailerDsn !== 'null://null';
    }

    #[Route(path: '/forgot-password', name: 'forgot_password')]
    public function requestAction(Request $request): Response
    {
        if (!self::emailEnabled($this->mailerDsn)) {
            throw new NotFoundHttpException('Sending email is not set up.');
        }

        $form = $this->createFormBuilder()
            ->add('login', TextType::class, [
                'label' => 'Username or email address',
                'constraints' => [new NotBlank()],
                'attr' => ['autocomplete' => 'username', 'autofocus' => true],
            ])
            ->add('send', SubmitType::class, [
                'label' => 'Send the link',
                'attr' => ['class' => 'btn btn-primary'],
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $login = trim((string)$form->get('login')->getData());
            $limited = !$this->limiter->create('ip-' . $request->getClientIp())->consume()->isAccepted()
                || !$this->limiter->create('login-' . mb_strtolower($login))->consume()->isAccepted();
            if ($limited) {
                $this->addFlash('danger', 'Too many requests. Please try again later.');
                return $this->redirectToRoute('forgot_password');
            }

            foreach ($this->usersFor($login) as $user) {
                $this->sendLink($user, $request);
            }

            // The same answer whether or not there is such an account.
            $this->addFlash('success',
                'If an account with an email address matches, we have sent it a link to set a new password. It is valid for one hour.');
            return $this->redirectToRoute('login');
        }

        return $this->render('security/forgot_password.html.twig', ['form' => $form]);
    }

    #[Route(path: '/reset-password/{token}', name: 'reset_password_token', requirements: ['token' => '[A-Za-z0-9_-]+'])]
    public function openLinkAction(Request $request, string $token): Response
    {
        $request->getSession()->set(self::SESSION_TOKEN, $token);
        return $this->redirectToRoute('reset_password');
    }

    #[Route(path: '/reset-password', name: 'reset_password')]
    public function resetAction(Request $request): Response
    {
        $token = $request->getSession()->get(self::SESSION_TOKEN);
        $user  = is_string($token) ? $this->userForToken($token) : null;
        if (!$user) {
            $request->getSession()->remove(self::SESSION_TOKEN);
            $this->addFlash('danger', 'This link is not valid any more. Please ask for a new one.');
            return $this->redirectToRoute(self::emailEnabled($this->mailerDsn) ? 'forgot_password' : 'login');
        }

        $form = $this->createFormBuilder()
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => 'The password fields must match.',
                'first_options' => [
                    'label' => 'New password',
                    'attr' => ['autocomplete' => 'new-password', 'minlength' => $this->minimumPasswordLength],
                    'help' => 'Minimum length: %count% characters',
                    'help_translation_parameters' => ['%count%' => $this->minimumPasswordLength],
                ],
                'second_options' => [
                    'label' => 'Repeat the new password',
                    'attr' => ['autocomplete' => 'new-password', 'minlength' => $this->minimumPasswordLength],
                ],
                'constraints' => [
                    new NotBlank(),
                    new Length(min: $this->minimumPasswordLength,
                        minMessage: 'Password should be {{ limit }}+ chars.'),
                ],
            ])
            ->add('save', SubmitType::class, [
                'label' => 'Set the new password',
                'attr' => ['class' => 'btn btn-primary'],
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user
                ->setPassword($this->passwordHasher->hashPassword($user, $form->get('plainPassword')->getData()))
                ->setPasswordReset(null, null);
            $this->em->flush();
            $request->getSession()->remove(self::SESSION_TOKEN);
            $this->dj->auditlog('user', $user->getUserid(), 'reset password by email', null, $user->getUsername());

            $this->addFlash('success', 'Your password has been changed. You can log in with it now.');
            return $this->redirectToRoute('login');
        }

        return $this->render('security/reset_password.html.twig', ['form' => $form, 'username' => $user->getUsername()]);
    }

    /** @return User[] the enabled accounts with an email address that $login names */
    private function usersFor(string $login): array
    {
        /** @var User[] $users */
        $users = $this->em->createQueryBuilder()
            ->from(User::class, 'u')
            ->select('u')
            ->andWhere('u.username = :login OR u.email = :login')
            ->andWhere('u.enabled = 1')
            ->andWhere("u.email IS NOT NULL AND u.email <> ''")
            ->setParameter('login', $login)
            ->getQuery()
            ->getResult();
        return $users;
    }

    private function userForToken(string $token): ?User
    {
        /** @var User|null $user */
        $user = $this->em->getRepository(User::class)->findOneBy([
            'passwordResetTokenHash' => hash('sha256', $token),
            'enabled' => true,
        ]);
        if (!$user || $user->getPasswordResetExpires() === null || $user->getPasswordResetExpires() < Utils::now()) {
            return null;
        }
        return $user;
    }

    private function sendLink(User $user, Request $request): void
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $user->setPasswordReset(hash('sha256', $token), (int)Utils::now() + self::TOKEN_LIFETIME);
        $this->em->flush();

        $locale = $user->getLocale() ?? $request->getLocale();
        $link = $this->generateUrl('reset_password_token', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
        $siteName = (string)$this->config->get('website_title');

        $email = (new Email())
            ->from($this->mailerFrom !== '' ? $this->mailerFrom : 'noreply@' . $request->getHost())
            ->to($user->getEmail())
            ->subject($this->translator->trans('Setting a new password for %site%', ['%site%' => $siteName], null, $locale))
            ->text($this->renderView('emails/reset_password.txt.twig', [
                'username' => $user->getUsername(),
                'link' => $link,
                'site' => $siteName,
                'locale' => $locale,
            ]));
        $this->mailer->send($email);
        $this->dj->auditlog('user', $user->getUserid(), 'sent password reset email', null, $user->getUsername());
    }
}
