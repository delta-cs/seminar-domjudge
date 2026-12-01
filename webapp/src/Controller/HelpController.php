<?php declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/help')]
class HelpController extends BaseController
{
    #[Route('', name: 'help')]
    public function helpAction(
        #[Autowire(env: 'MAILER_DSN')]
        string $mailerDsn,
    ): Response {
        return $this->render('help/page.html.twig', [
            'forgot_password_enabled' => PasswordResetController::emailEnabled($mailerDsn),
        ]);
    }
}
