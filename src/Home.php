<?php

namespace Studio;

use Nytodev\InertiaBundle\Service\Inertia;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class Home
{
    public function __invoke(Inertia $inertia, Workspace $workspace): Response
    {
        return $inertia->render('Home', $workspace->state() + ['token' => getenv('SURFACE_STUDIO_TOKEN')]);
    }

    public function action(Request $request, Workspace $workspace): JsonResponse
    {
        if ($request->headers->get('Origin') !== 'http://127.0.0.1:8731'
            || !hash_equals(getenv('SURFACE_STUDIO_TOKEN'), (string) $request->headers->get('X-Studio-Token'))) {
            return new JsonResponse(['error' => 'Reload Studio to reconnect.'], 403);
        }
        try {
            $input = $request->toArray();
            $result = $workspace->action($input);
            return new JsonResponse($result + $workspace->state());
        } catch (\InvalidArgumentException $error) {
            return new JsonResponse(['error' => $error->getMessage()], 422);
        }
    }

    public function download(int $id, Request $request, Workspace $workspace): Response
    {
        if ($request->headers->get('Origin') !== 'http://127.0.0.1:8731'
            || !hash_equals(getenv('SURFACE_STUDIO_TOKEN'), (string) $request->request->get('token'))) {
            return new Response('Forbidden', 403);
        }
        try {
            $file = $workspace->artifact($id, $request->request->get('signature') === '1');
            $response = new BinaryFileResponse($file, headers: ['Content-Type'=>'application/octet-stream'], public: false);
            return $response->setContentDisposition('attachment', basename($file));
        } catch (\InvalidArgumentException) {
            return new Response('Artifact unavailable', 404);
        }
    }
}
