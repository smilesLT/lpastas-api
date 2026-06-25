<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HomeController extends AbstractController
{
    #[Route('/', name: 'home', methods: ['GET'])]
    public function __invoke(): Response
    {
        $readmePath = $this->getParameter('kernel.project_dir') . '/README.md';
        $readme = file_exists($readmePath) ? file_get_contents($readmePath) : '# README not found';

        return $this->render('home/index.html.twig', [
            'readme' => $readme,
        ]);
    }
}
