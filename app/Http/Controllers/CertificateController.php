<?php

namespace App\Http\Controllers;

use App\Enums\StaffPage;
use App\Models\Certificate;
use App\Models\CertificateTemplate;
use App\Support\CertificateRenderer;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class CertificateController extends Controller
{
    /**
     * A delegate or ambassador downloading their own released certificate. Staff who can
     * see the certificates page can open anyone's, released or not.
     */
    public function download(Certificate $certificate, CertificateRenderer $renderer): Response
    {
        $user = Auth::user();
        $isStaff = $user->canViewPage(StaffPage::Certificates);
        $isOwner = $certificate->isReleased() && $certificate->isOwnedBy($user);

        abort_unless($isStaff || $isOwner, 404);

        // Only the person themselves counts as a download, not an admin previewing them.
        if ($isOwner && ! $isStaff && ! $user->isPreviewingRole() && $certificate->downloaded_at === null) {
            $certificate->forceFill(['downloaded_at' => now()])->saveQuietly();
        }

        return response($renderer->pdf($certificate->load('template')), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($isStaff && ! $isOwner ? 'inline' : 'attachment').'; filename="'.$certificate->fileName().'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * A small JPEG of a design with a sample name, for placing the name on the staff page.
     */
    public function preview(Request $request, CertificateTemplate $template, CertificateRenderer $renderer): Response
    {
        abort_unless($template->isReady(), 404);

        $name = trim((string) $request->query('name')) ?: 'Muhammad Abdullah Khan';

        return response($renderer->jpeg($template, mb_substr($name, 0, 80), 82, 1400), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
