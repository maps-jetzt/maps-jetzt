<?php declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HomeController extends AbstractController
{
    public function __construct(
        #[Autowire('%tiles.host%')]
        private readonly string $tilesHost,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(Request $request): Response
    {
        // Die Subdomains haben keine eigene Startseite.
        if (in_array($request->getHost(), ['heat.maps.jetzt', 'static.maps.jetzt', $this->tilesHost], true)) {
            return $this->redirect('https://maps.jetzt/');
        }

        return $this->render('home.html.twig');
    }
}
