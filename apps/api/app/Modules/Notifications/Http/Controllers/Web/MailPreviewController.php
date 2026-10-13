<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Controllers\Web;

use App\Modules\Notifications\Support\Locales;
use App\Modules\Notifications\Support\MailPreviewGate;
use App\Modules\Notifications\Support\MailPreviewRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Traits\Localizable;

/**
 * The e-mail previews (FEEDBACK_R1 §12.3), never in production and elsewhere only when
 * MailPreviewGate allows it (`local`, or `DEMO_MAIL_PREVIEW=true`):
 *
 *   GET /dev/mail-previews                         every registered e-mail, by group, with its subject
 *   GET /dev/mail-previews/{key}?locale=ar|en       one e-mail rendered with sample data through the
 *                                                  real mailable, layout and theme
 *
 * Sample data is built in memory: nothing is stored or sent. Responses are `noindex` and
 * `no-store`.
 */
final class MailPreviewController
{
    use Localizable;

    private const array HEADERS = [
        'X-Robots-Tag' => 'noindex, nofollow',
        'Cache-Control' => 'no-store, private',
    ];

    public function __construct(private readonly MailPreviewRegistry $registry) {}

    public function index(Request $request): Response
    {
        abort_unless(MailPreviewGate::enabled(), 404);

        $base = rtrim($request->url(), '/');
        $groups = [];

        foreach ($this->registry->grouped() as $group => $keys) {
            foreach ($keys as $key) {
                $groups[$group][$key] = [
                    'ar' => $base.'/'.$key.'?locale=ar',
                    'en' => $base.'/'.$key.'?locale=en',
                    'subject_ar' => $this->subject($key, 'ar'),
                    'subject_en' => $this->subject($key, 'en'),
                ];
            }
        }

        $html = $this->withLocale('ar', static fn (): string => view('notifications::preview.index', ['groups' => $groups])->render());

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', ...self::HEADERS]);
    }

    public function show(Request $request, string $key): Response
    {
        abort_unless(MailPreviewGate::enabled() && $this->registry->has($key), 404);

        $locale = Locales::normalize($request->query('locale') === null ? 'ar' : $request->string('locale')->toString());

        $html = $this->withLocale($locale, fn (): string => self::render($this->registry->make($key, $locale), $locale));

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', ...self::HEADERS]);
    }

    private function subject(string $key, string $locale): string
    {
        return $this->withLocale($locale, function () use ($key, $locale): string {
            $mail = $this->registry->make($key, $locale);

            if ($mail instanceof MailMessage) {
                return (string) $mail->subject;
            }

            $mail->locale($locale);

            return method_exists($mail, 'envelope') ? (string) $mail->envelope()->subject : (string) $mail->subject;
        });
    }

    public static function render(Mailable|MailMessage $mail, string $locale): string
    {
        if ($mail instanceof MailMessage) {
            return (string) $mail->render();
        }

        return $mail->locale($locale)->render();
    }
}
