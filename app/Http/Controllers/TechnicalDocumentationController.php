<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Documentation\DocumentationFolderService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class TechnicalDocumentationController extends Controller
{
    /**
     * Explicit catalogue of approved technical documentation.
     *
     * Request parameters never resolve arbitrary filesystem paths.
     * Core permissions are mandatory for every documentation endpoint.
     */
    private const DOCUMENTS = [
        'module-scaffold-overview' => [
            'title' => 'SarionOS Module Scaffold Overview',
            'description' => 'Generic module foundation, ownership boundaries, runtime architecture and documentation infrastructure.',
            'filename' => 'module-scaffold-overview.md',
        ],
    ];

    private function authorizeRead(): void
    {
        $permissions = session(
            "sarionos_allowed_access_keys",
            []
        );

        abort_unless(
            is_array($permissions)
            && in_array(
                DocumentationFolderController::readPermission(),
                $permissions,
                true
            ),
            403,
            "Access denied."
        );
    }

    public function index(
        DocumentationFolderService $folders
    ): View {
        $this->authorizeRead();

        $documents = [];

        foreach (self::DOCUMENTS as $key => $document) {
            $path = $this->documentPath($key);
            $content = $this->readDocument($path);

            preg_match(
                '/^Version:\s*([^\r\n]+)$/m',
                $content,
                $version
            );

            preg_match(
                '/^Date:\s*([^\r\n]+)$/m',
                $content,
                $date
            );

            $documents[] = [
                'key' => $key,
                'title' => $document['title'],
                'description' => $document['description'],
                'version' => trim($version[1] ?? ''),
                'date' => trim($date[1] ?? ''),
            ];
        }

        $library = $folders->library(
            $documents,
            static fn (string $operation): bool =>
                $operation === "list"
        );

        return view('documentation.index', $library);
    }

    public function placeDocument(
        Request $request,
        DocumentationFolderService $folders
    ): \Illuminate\Http\JsonResponse {
        $permissions = $request->session()->get(
            'sarionos_allowed_access_keys',
            []
        );

        $allowed = is_array($permissions)
            && in_array(
                DocumentationFolderController::readPermission(),
                $permissions,
                true
            )
            && in_array(
                DocumentationFolderController::managePermission(),
                $permissions,
                true
            );

        abort_unless($allowed, 403, 'Access denied.');

        $document = (string) $request->route('document', '');

        $this->documentPath($document);

        $data = $request->validate([
            'folder_id' => ['present', 'nullable', 'uuid'],
        ]);

        $placement = $folders->placeDocument(
            $document,
            $data['folder_id'],
            array_keys(self::DOCUMENTS),
            static fn (string $operation): bool =>
                $allowed && in_array(
                    $operation,
                    ['list', 'place'],
                    true
                )
        );

        return response()->json([
            'ok' => true,
            'operation' => 'place',
            'document_key' => $placement['document_key'],
            'folder_id' => $placement['folder_id'],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(
        Request $request
    ): View {
        $this->authorizeRead();

        $document = (string) $request->route('document', '');
        $path = $this->documentPath($document);
        $content = $this->readDocument($path);

        $title = self::DOCUMENTS[$document]['title'];

        $html = Str::markdown($content, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        return view('documentation.show', [
            'documentKey' => $document,
            'title' => $title,
            'html' => $html,
        ]);
    }

    public function download(
        Request $request
    ): BinaryFileResponse {
        $this->authorizeRead();

        $document = (string) $request->route('document', '');
        $path = $this->documentPath($document);

        return response()->download(
            $path,
            self::DOCUMENTS[$document]['filename'],
            [
                'Content-Type' => 'text/markdown; charset=UTF-8',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]
        )->setPrivate();
    }

    private function documentPath(string $document): string
    {
        abort_unless(isset(self::DOCUMENTS[$document]), 404);

        $directory = realpath(base_path('docs'));

        abort_unless($directory !== false, 503);

        $candidate = $directory
            . DIRECTORY_SEPARATOR
            . self::DOCUMENTS[$document]['filename'];

        abort_if(is_link($candidate), 404);

        $path = realpath($candidate);

        abort_unless(
            $path !== false
            && dirname($path) === $directory
            && is_file($path)
            && is_readable($path),
            404
        );

        return $path;
    }

    private function readDocument(string $path): string
    {
        $content = file_get_contents($path);

        abort_unless(is_string($content), 503);

        return $content;
    }
}
