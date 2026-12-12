<?php

namespace App\Http\Controllers;

use Code4Recovery\Spec;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;
use App\Exceptions\FeedException;
use App\Support\FeedIdentity;
use App\Support\UsageRecorder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Exception;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\FpdiException;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;

class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;

    private static Spec $spec;

    /** Maximum size of each uploaded cover PDF, in kilobytes (5 MB). */
    private const COVER_MAX_KB = 5120;

    /** Maximum page count of each uploaded cover PDF. */
    private const COVER_MAX_PAGES = 10;

    /** Allowed difference between a cover page and the requested paper size, in points (1/8 inch). */
    private const COVER_SIZE_TOLERANCE_PT = 9;

    /**
     * Columns the Sheets row-mapping in fetchMeetingData() and pdf() reads unconditionally
     * (no isset() guard). A sheet missing any of these crashes the mapping with an
     * "Undefined array key" error instead of failing cleanly.
     *
     * @var list<string>
     */
    private const REQUIRED_SHEET_COLUMNS = ['day', 'time', 'types'];

    /** Response body when `/pdf` is requested without a feed URL (bots, bookmarks, PDF viewers re-requesting). */
    public const MISSING_FEED_MESSAGE = 'No meeting feed URL was provided. Start from the form at the home page.';

    /** Shown when a feed address leads to this server or a private network instead of a public website. */
    public const PRIVATE_ADDRESS_MESSAGE = "That address isn't a public website, so we can't read a feed from it.";

    /** Shown when a feed's site answers with a bot-protection page instead of the feed. */
    public const BLOCKED_MESSAGE = "This site's security software is blocking our request, so we can't read the meeting feed. The address may still be correct. Please ask the site's web host to allow requests to it from pdf.code4recovery.org.";

    /**
     * Text found only in bot-protection pages: Imunify360's "One moment, please..." check, then Cloudflare's.
     *
     * @var list<string>
     */
    private const BLOCK_PAGE_MARKERS = [
        'wsidchk',
        '<title>Attention Required! | Cloudflare</title>',
        '<title>Just a moment...</title>',
    ];

    /** Shown when one visitor requests feeds more often than the `feeds` rate limit allows. */
    public const TOO_MANY_REQUESTS_MESSAGE = 'Too many requests. Please wait a minute and try again.';

    public function __construct(private readonly UsageRecorder $usage)
    {
        self::$spec = new Spec();
    }

    /**
     * Build the message for a failed connection to the feed URL.
     *
     * Sheets requests hit the internal Sheets API URL, which embeds GOOGLE_API_KEY;
     * Guzzle's connection-exception message ends with " for <that URL>", so it must
     * never be echoed back to the caller for a Sheets request. Plain JSON feeds use
     * a URL the caller typed themselves, so the underlying message is still useful.
     */
    private function connectionFailureMessage(bool $googleSheet, Exception $e): string
    {
        if ($googleSheet) {
            return 'Could not fetch data. Please check the address.';
        }

        return 'Could not fetch data. Please check the address. Received the following message: ' . $e->getMessage();
    }

    /**
     * Request a meeting feed or Google Sheet.
     *
     * Feeds are requested over IPv4 because some sites' bot protection blocks
     * cloud servers' IPv6 addresses. Sheets keep the default, because a Google
     * API key can be restricted by address.
     *
     * @throws FeedException When a feed address, or one it redirects to, isn't public
     */
    private function requestFeed(string $url, bool $googleSheet): Response
    {
        $options = ['verify' => false];
        $refused = false;

        if (! $googleSheet) {
            $options['force_ip_resolve'] = 'v4';
        }

        // Local development reads feeds from this machine, such as `.test` sites.
        if (! $googleSheet && ! app()->environment('local')) {
            // Runs once curl has connected but before it sends anything, for the first request and every
            // redirect, so it sees where the address really leads however it was written.
            $options['curl'][CURLOPT_PREREQFUNCTION] = function ($curl, string $ip) use (&$refused): int {
                $refused = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false;

                return $refused ? CURL_PREREQFUNC_ABORT : CURL_PREREQFUNC_OK;
            };
        }

        try {
            return Http::withOptions($options)->get($url);
        } catch (Exception $e) {
            throw $refused ? new FeedException(self::PRIVATE_ADDRESS_MESSAGE, 'fetch_failed') : $e;
        }
    }

    /**
     * Request the feed or Google Sheet a visitor entered and return its decoded JSON.
     *
     * @return array<mixed> A list of meetings, or the Sheets API response with a non-empty `values`
     * @throws FeedException When it can't be downloaded, is blocked, or doesn't contain usable data
     */
    private function fetchFeed(string $json, bool $googleSheet): array
    {
        $url = $googleSheet
            ? 'https://sheets.googleapis.com/v4/spreadsheets/' . explode('/', $json)[5] . '/values/A1:ZZ?key=' . getenv('GOOGLE_API_KEY')
            : $json;

        try {
            $response = $this->requestFeed($url, $googleSheet);
        } catch (FeedException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new FeedException($this->connectionFailureMessage($googleSheet, $e), 'fetch_failed');
        }

        if (! $googleSheet && $this->isBlocked($response)) {
            throw new FeedException(self::BLOCKED_MESSAGE, 'blocked', $response->status());
        }

        if ($response->failed()) {
            throw new FeedException($this->failedResponseMessage($googleSheet, $response->status()), 'fetch_failed', $response->status());
        }

        $data = $response->json();

        if ($googleSheet && empty($data['values'])) {
            throw new FeedException('Could not get Google Sheet values. Response was ' . substr(trim($response->body()), 0, 100) . '…', 'parse_failed');
        }

        if (! is_array($data)) {
            throw new FeedException('Could not parse JSON data. Response was ' . substr(trim($response->body()), 0, 100) . '…', 'parse_failed');
        }

        if (! $googleSheet && $this->isErrorMessage($data)) {
            $message = $data['message'] ?? $data['error'] ?? null;

            throw new FeedException(
                'The feed returned an error instead of meetings' . (is_string($message) ? ': ' . Str::limit($message, 100) : '.'),
                'parse_failed',
            );
        }

        return $data;
    }

    /**
     * Whether a response is a bot-protection page rather than the feed. These can arrive
     * with a 200 status, so the page itself has to be checked.
     */
    private function isBlocked(Response $response): bool
    {
        if ($response->header('cf-mitigated') !== '') {
            return true;
        }

        if ($response->successful() && is_array($response->json())) {
            return false;
        }

        $markers = $response->status() === 403
            ? [...self::BLOCK_PAGE_MARKERS, '<center>openresty</center>']
            : self::BLOCK_PAGE_MARKERS;

        return Str::contains($response->body(), $markers);
    }

    /**
     * Whether decoded JSON is an error like `{"message": "…"}`. Meetings are always arrays,
     * whether the feed is a list or keyed by ID, so a named text or number value means it isn't a feed.
     *
     * @param array<mixed> $data
     */
    private function isErrorMessage(array $data): bool
    {
        return ! array_is_list($data) && count(array_filter($data, 'is_array')) < count($data);
    }

    private function failedResponseMessage(bool $googleSheet, int $status): string
    {
        if ($googleSheet) {
            return 'Could not fetch data. Please check that the Google Sheet sharing settings enable anyone with the link to view.';
        }

        return match ($status) {
            401 => 'Data is protected. If you are using 12 Step Meeting List, consider setting data sharing to open.',
            403 => 'Got a forbidden (403) error. Please check the JSON feed address.',
            404 => 'Received a page not found (404) error. Please check the JSON feed address.',
            500 => 'Received an internal server (500) error. Please check the JSON feed address.',
            default => 'Could not fetch data. Please check the JSON feed address.',
        };
    }

    /**
     * Error text can quote the feed, so it is sent as plain text: a browser must never run it as a web page.
     */
    private function feedErrorResponse(FeedException $e): \Illuminate\Http\Response
    {
        $this->usage->outcome($e->outcome, $e->upstreamStatus);

        return response($e->getMessage(), 422, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /**
     * @param list<string> $headers Slugified Sheets header row
     * @throws FeedException When a column the row-mapping requires is missing
     */
    private function assertRequiredSheetColumns(array $headers): void
    {
        $missing = array_diff(self::REQUIRED_SHEET_COLUMNS, $headers);

        if (!empty($missing)) {
            throw new FeedException('The Google Sheet is missing required columns: ' . implode(', ', $missing) . '.', 'parse_failed');
        }
    }

    /**
     * Fetch meeting data from a JSON feed or Google Sheets URL.
     *
     * @throws Exception When data cannot be fetched or parsed
     */
    private function fetchMeetingData(string $json): array
    {
        // Is it a Google Sheet?
        $googleSheet = Str::startsWith($json, 'https://docs.google.com/spreadsheets/d/');

        $meetings = $this->fetchFeed($json, $googleSheet);

        if ($googleSheet) {
            $headers = array_map(function ($header) {
                return Str::slug($header, '_');
            }, array_shift($meetings['values']));

            $this->assertRequiredSheetColumns($headers);

            $header_count = count($headers);

            $types = self::$spec->getTypesByLanguage('en');
            $type_lookup = array_flip(array_map('strtolower', $types));

            $strings_days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

            $meetings = array_map(function ($row) use ($headers, $header_count, $strings_days, $type_lookup) {
                $row_count = count($row);
                if ($row_count > $header_count) {
                    $row = array_slice($row, 0, $header_count);
                } elseif ($row_count < $header_count) {
                    $row = array_pad($row, $header_count, '');
                }
                $meeting = array_combine($headers, $row);

                if (in_array($meeting['day'], $strings_days)) {
                    $meeting['day'] = array_search($meeting['day'], $strings_days);
                }

                // Format time
                $meeting['time'] = date('H:i', strtotime($meeting['time']));

                // Arrayify types
                $meeting['types'] = array_map('strtolower', array_map('trim', explode(',', $meeting['types'])));

                // Filter out custom types
                $meeting['types'] = array_filter($meeting['types'], function ($type) use ($type_lookup) {
                    return array_key_exists($type, $type_lookup);
                });

                // Convert types to codes
                $meeting['types'] = array_map(function ($type) use ($type_lookup) {
                    return $type_lookup[$type];
                }, $meeting['types']);

                return $meeting;
            }, $meetings['values']);
        }

        // Where $meetings[n]['day'] is an array, create separate values for each day
        foreach ($meetings as $key => $entry) {
            if (isset($entry['day']) && is_array($entry['day'])) {
                $days = array_filter($entry['day'], 'strlen');
                $first = reset($days);
                foreach ($days as $day) {
                    if ($day == $first) {
                        $meetings[$key]['day'] = $day;
                    } else {
                        $new_meeting = $entry;
                        $new_meeting['day'] = $day;
                        $new_meeting['slug'] .= '-' . $day;
                        $meetings[] = $new_meeting;
                    }
                }
            }
        }

        return $meetings;
    }

    /**
     * Extract unique region names from meeting data.
     *
     * @param array $meetings Raw meeting data
     * @return array Sorted list of unique region names
     */
    private function extractRegions(array $meetings): array
    {
        $regions = [];

        foreach ($meetings as $meeting) {
            $meeting = (object) $meeting;

            // Build region path from regions array (ordered parent to child)
            if (!empty($meeting->regions)) {
                if (is_string($meeting->regions)) {
                    $meeting->regions = array_map('trim', explode('>', $meeting->regions));
                }

                // Add each level of the hierarchy so parent nodes exist in the tree
                $path = [];
                foreach ($meeting->regions as $part) {
                    $path[] = $part;
                    $regions[implode(': ', $path)] = true;
                }
            } elseif (!empty($meeting->city)) {
                $regions_formatted = $meeting->city;
                if (!empty($meeting->state)) {
                    $regions_formatted .= ', ' . $meeting->state;
                }
                $regions[$regions_formatted] = true;
            } else {
                $regions[''] = true;
            }
        }

        $regionList = array_keys($regions);
        sort($regionList, SORT_NATURAL | SORT_FLAG_CASE);

        return $regionList;
    }

    /**
     * Validate the optional front/back cover uploads and confirm every page of each
     * matches the requested paper size. Runs before the feed is fetched so a bad upload
     * costs nothing.
     *
     * @return array{front: ?string, back: ?string} Paths to PHP's request-scoped upload temp files
     * @throws Exception With a user-facing message when a cover cannot be used
     */
    private function validateCovers(float $width, float $height): array
    {
        $rules = ['nullable', 'file', 'mimetypes:application/pdf', 'max:' . self::COVER_MAX_KB];

        $validator = Validator::make(request()->all(), [
            'front' => $rules,
            'back' => $rules,
        ], [
            'file' => 'The :attribute cover failed to upload.',
            'mimetypes' => 'The :attribute cover must be a PDF file.',
            'max' => 'The :attribute cover must be 5 MB or smaller.',
        ]);

        if ($validator->fails()) {
            throw new Exception($validator->errors()->first());
        }

        $covers = ['front' => null, 'back' => null];

        foreach (array_keys($covers) as $side) {
            $file = request()->file($side);
            if ($file === null) {
                continue;
            }

            if (file_get_contents($file->getRealPath(), false, null, 0, 5) !== '%PDF-') {
                throw new Exception(sprintf('The %s cover must be a PDF file.', $side));
            }

            $this->assertCoverMatchesPaper($side, $file->getRealPath(), $width, $height);
            $covers[$side] = $file->getRealPath();
        }

        return $covers;
    }

    /**
     * Open a cover with FPDI and check its page count and the size of every page.
     *
     * @throws Exception With a user-facing message naming the offending size or problem
     */
    private function assertCoverMatchesPaper(string $side, string $path, float $width, float $height): void
    {
        $reader = new Fpdi('P', 'pt');

        try {
            $pageCount = $reader->setSourceFile($path);

            if ($pageCount > self::COVER_MAX_PAGES) {
                throw new Exception(sprintf('The %s cover has %d pages; the limit is %d.', $side, $pageCount, self::COVER_MAX_PAGES));
            }

            for ($page = 1; $page <= $pageCount; $page++) {
                $size = $reader->getTemplateSize($reader->importPage($page));

                if (abs($size['width'] - $width) > self::COVER_SIZE_TOLERANCE_PT
                    || abs($size['height'] - $height) > self::COVER_SIZE_TOLERANCE_PT) {
                    throw new Exception(sprintf(
                        'Your %s cover is %s x %s in (page %d) but the directory is %s x %s in. Cover pages must match the paper size.',
                        $side,
                        $this->inches($size['width']),
                        $this->inches($size['height']),
                        $page,
                        $this->inches($width),
                        $this->inches($height)
                    ));
                }
            }
        } catch (FpdiException $e) {
            $hint = ($e instanceof CrossReferenceException && $e->getCode() === CrossReferenceException::ENCRYPTED)
                ? 'It is password-protected; remove the password and try again.'
                : 'Please re-export it as a standard PDF and try again.';

            throw new Exception(sprintf('The %s cover could not be read. %s', $side, $hint));
        }
    }

    /**
     * Format a length in points as inches with up to two decimals and no trailing zeros.
     */
    private function inches(float $points): string
    {
        return rtrim(rtrim(number_format($points / 72, 2, '.', ''), '0'), '.');
    }

    /**
     * Merge PDF files page-by-page, in order, into one document.
     *
     * @param list<string> $paths
     */
    private function mergePdfFiles(array $paths): string
    {
        $merger = new Fpdi();

        foreach ($paths as $path) {
            $pageCount = $merger->setSourceFile($path);
            for ($i = 1; $i <= $pageCount; $i++) {
                $tplId = $merger->importPage($i);
                $size = $merger->getTemplateSize($tplId);
                $merger->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $merger->useTemplate($tplId);
            }
        }

        return $merger->Output('S');
    }

    /**
     * Create an empty temp file that PHP deletes at shutdown, so it is removed even when
     * the request dies from a fatal error (memory exhaustion, execution time limit).
     */
    private function makeTempFile(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        register_shutdown_function(fn () => $this->deleteTempFile($path));

        return $path;
    }

    private function deleteTempFile(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }

    private function pdfResponse(string $bytes, string $filename, bool $stream): \Illuminate\Http\Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($stream ? 'inline' : 'attachment') . '; filename="' . $filename . '"',
        ]);
    }

    public function home(): \Inertia\Response
    {
        $json = request('json');

        // Screen 1: No JSON URL provided - show simple URL input form
        if (! FeedIdentity::isUsable($json)) {
            return Inertia::render('Home', ['screen' => 1]);
        }

        // Screen 2: JSON URL provided - fetch data and show full form with regions
        try {
            $meetings = $this->fetchMeetingData($json);
            $availableRegions = $this->extractRegions($meetings);
        } catch (Exception $e) {
            $e instanceof FeedException
                ? $this->usage->outcome($e->outcome, $e->upstreamStatus)
                : $this->usage->outcome('parse_failed');

            return Inertia::render('Home', [
                'screen' => 1,
                'error' => $e->getMessage(),
            ]);
        }

        // Form defaults
        $width = request('width', 4.25);
        $height = request('height', 11);
        $numbering = request('numbering', 1);

        // Define options for Screen 2
        $fonts = [
            'sans-serif' => 'Sans Serif',
            'serif' => 'Serif',
        ];

        $font_sizes = array_combine($sizes = [8, 9, 10, 11, 12, 16, 20, 24], array_map(fn($i) => "{$i} px", $sizes));

        $modes = [
            'download' => 'Download',
            'stream' => 'Stream',
        ];

        $options = [
            'legend' => [
                'label' => 'Meeting Types Legend',
                'checked' => false,
            ],
            'pagebreaks' => [
                'label' => 'Page Breaks After Groups',
                'checked' => true,
            ],
            'long_address' => [
                'label' => 'Show Long Address on Every Meeting',
                'checked' => false,
            ],
            'time_24hr' => [
                'label' => '24-Hour Time Format',
                'checked' => false,
            ],
        ];

        $languages = self::$spec->getLanguages();

        $group_by = [
            'day-region' => 'Day → Region',
            'day' => 'Day',
            'region-day' => 'Region → Day',
        ];

        $types = self::$spec->getTypesByLanguage('en');

        return Inertia::render('Home', [
            'screen' => 2,
            'json' => $json,
            'availableRegions' => $availableRegions,
            'fonts' => $fonts,
            'font_sizes' => $font_sizes,
            'modes' => $modes,
            'options' => $options,
            'languages' => $languages,
            'types' => $types,
            'group_by' => $group_by,
            'width' => $width,
            'height' => $height,
            'numbering' => $numbering,
        ]);
    }

    public function pdf()
    {
        // Set to true to preview output as a normal blade template in browser
        $debug = false;

        $language = request('language');
        if (!is_string($language) || !array_key_exists($language, self::$spec->getLanguages())) {
            $language = 'en';
        }

        // Set font based on font choice & language (CJK languages need different fonts)
        $baseFont = 'Noto';
        $fontStyle = request('font') === 'sans-serif' ? ' Sans' : ' Serif';
        $fontSuffix = match ($language) {
            'ja' => ' JP',
            'th' => ' Thai',
            default => '',
        };
        $font = $baseFont . $fontStyle . $fontSuffix;
        $font_size = request('font_size', 12);  // Default font size is 12 if none is provided

        //parse input
        $json = request('json');
        if (! FeedIdentity::isUsable($json)) {
            return response(self::MISSING_FEED_MESSAGE, 422);
        }
        $width = floatval(request('width', 4.25)) * 72;
        $height = floatval(request('height', 11)) * 72;
        $numbering = request('numbering', false);
        if ($numbering) $numbering = intval($numbering);
        $type = request('type', false);
        $stream = request('mode') === 'stream';
        $options = request('options', []);
        $group_by = request('group_by', 'day-region');
        $types = self::$spec->getTypesByLanguage($language);

        try {
            $covers = $this->validateCovers($width, $height);
        } catch (Exception $e) {
            $this->usage->outcome('cover_rejected');

            return response($e->getMessage(), 422);
        }

        // Set PDF filename based on choices
        $pdf_name = sprintf(
            '%sx%s_%s-grouped_%s_directory.pdf',
            str_replace('.', '.', request('width')),
            str_replace('.', '.', request('height')),
            $group_by,
            date('Y-m-d')
        );

        //process data
        $strings = [
            'de' => [
                'days' => ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'],
                'noon' => 'Mittag',
                'midnight' => 'Mitternacht',
                'no_name' => 'Unbenanntes Meeting',
                'meeting_types' => 'Meetingarten',
            ],
            'en' => [
                'days' => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
                'noon' => 'Noon',
                'midnight' => 'Midnight',
                'no_name' => 'Unnamed Meeting',
                'meeting_types' => 'Meeting Types',
            ],
            'es' => [
                'days' => ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'],
                'noon' => 'Mediodía',
                'midnight' => 'Doce',
                'no_name' => 'Reunión sin nombre',
                'meeting_types' => 'Tipos de reuniones',
            ],
            'fr' => [
                'days' => ['Dimanche', 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi'],
                'noon' => 'Midi',
                'midnight' => 'Minuit',
                'no_name' => 'Réunion sans nom',
                'meeting_types' => 'Types de réunions',
            ],
            'ja' => [
                'days' => ['日曜日', '月曜日', '火曜日', '水曜日', '木曜日', '金曜日', '土曜日'],
                'noon' => 'Midi',
                'midnight' => 'Minuit',
                'no_name' => 'Réunion sans nom',
                'meeting_types' => '会議の種類'
            ],
            'lv' => [
                'days' => ['Svētdiena', 'Pirmdiena', 'Otrdiena', 'Trešdiena', 'Ceturtdiena', 'Piektdiena', 'Sestdiena'],
                'noon' => 'Pusdienlaiks',
                'midnight' => 'Pusnakts',
                'no_name' => 'Sapulce bez nosaukuma',
                'meeting_types' => 'Sapulču veidi',
            ],
            'nl' => [
                'days' => ['Zondag', 'Maandag', 'Dinsdag', 'Woensdag', 'Donderdag', 'Vrijdag', 'Zaterdag'],
                'noon' => 'Middag',
                'midnight' => 'Middernacht',
                'no_name' => 'Naamloze vergadering',
                'meeting_types' => 'Soorten vergaderingen',
            ],
            'pt' => [
                'days' => ['Domingo', 'Segunda-feira', 'Terça-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sábado'],
                'noon' => 'Meio dia',
                'midnight' => 'Meia noite',
                'no_name' => 'Reunião sem nome',
                'meeting_types' => 'Tipos de reunião',
            ],
            'sk' => [
                'days' => ['nedeľa', 'pondelok', 'utorok', 'streda', 'štvrtok', 'piatok', 'sobota'],
                'noon' => 'poludnie',
                'midnight' => 'Polnoc',
                'no_name' => 'Nemenované stretnutie',
                'meeting_types' => 'Typy stretnutí',
            ],
            'sv' => [
                'days' => ['Söndag', 'Måndag', 'Tisdag', 'Onsdag', 'Torsdag', 'Fredag', 'Lördag'],
                'noon' => 'Middag',
                'midnight' => 'Midnatt',
                'no_name' => 'Namnlöst möte',
                'meeting_types' => 'Mötestyper',
            ],
            'th' => [
                'days' => ['วันอาทิตย์', 'วันจันทร์', 'วันอังคาร', 'วันพุธ', 'วันพฤหัสบดี', 'วันศุกร์', 'วันเสาร์'],
                'noon' => 'เที่ยงวัน',
                'midnight' => 'เที่ยงคืน',
                'no_name' => 'ประชุมที่ไม่มีชื่อ',
                'meeting_types' => 'ประเภทการประชุม',
            ]
        ];

        // Set translated Meeting Types heading
        $meeting_types_heading = $strings[$language]['meeting_types'];

        //is it google sheet?
        $googleSheet = Str::startsWith($json, 'https://docs.google.com/spreadsheets/d/');

        try {
            $meetings = $this->fetchFeed($json, $googleSheet);
        } catch (FeedException $e) {
            return $this->feedErrorResponse($e);
        }

        if ($googleSheet) {
            $headers = array_map(function ($header) {
                return Str::slug($header, '_');
            }, array_shift($meetings['values']));

            try {
                $this->assertRequiredSheetColumns($headers);
            } catch (FeedException $e) {
                return $this->feedErrorResponse($e);
            }

            $header_count = count($headers);

            $type_lookup = array_flip(array_map('strtolower', $types));

            $meetings = array_map(function ($row) use ($headers, $header_count, $strings, $type_lookup) {
                $row_count = count($row);
                if ($row_count > $header_count) {
                    $row = array_slice($row, 0, $header_count);
                } elseif ($row_count < $header_count) {
                    $row = array_pad($row, $header_count, '');
                }
                $meeting = array_combine($headers, $row);

                if (in_array($meeting['day'], $strings['en']['days'])) {
                    $meeting['day'] = array_search($meeting['day'], $strings['en']['days']);
                }

                //format time
                $meeting['time'] = date('H:i', strtotime($meeting['time']));

                //arrayify types
                $meeting['types'] = array_map('strtolower', array_map('trim', explode(',', $meeting['types'])));

                //filter out custom types
                $meeting['types'] = array_filter($meeting['types'], function ($type) use ($type_lookup) {
                    return array_key_exists($type, $type_lookup);
                });

                //convert types to codes
                $meeting['types'] = array_map(function ($type) use ($type_lookup) {
                    return $type_lookup[$type];
                }, $meeting['types']);

                return $meeting;
            }, $meetings['values']);
        }

        // Where $meetings[n]['day'] is an array, create separate values for each day
        foreach ($meetings as $key => $entry) {
            if (isset($entry['day']) && is_array($entry['day'])) {
                // Remove non zero empty values (NULL, FALSE & '')
                $days = array_filter($entry['day'], 'strlen');
                $first = reset($days);
                foreach ($days as $day) {
                    if ($day == $first) {
                        $meetings[$key]['day'] = $day;
                    } else {
                        $new_meeting = $entry;
                        $new_meeting['day'] = $day;
                        $new_meeting['slug'] .= '-' . $day;
                        $meetings[] = $new_meeting;
                    }
                }
            }
        }

        //make a laravel collection, sort, & sanitize
        $meetings = collect($meetings)->map(function ($meeting) {
            //convert to object
            $meeting = (object) $meeting;

            //make sure types is an array
            if (!isset($meeting->types) || !is_array($meeting->types)) {
                $meeting->types = [];
            }

            if (empty($meeting->formatted_address)) {
                if (!empty($meeting->full_address)) {
                    //full address alias (GSO)
                    $meeting->formatted_address = $meeting->full_address;
                } else {
                    //try to construct formatted address
                    $meeting->formatted_address = '';
                    if (!empty($meeting->address)) {
                        $meeting->formatted_address .= $meeting->address;
                    }
                    if (!empty($meeting->city)) {
                        $meeting->formatted_address .= ', ' . $meeting->city;
                    }
                    if (!empty($meeting->state)) {
                        $meeting->formatted_address .= ', ' . $meeting->state;
                    }
                    if (!empty($meeting->postal_code)) {
                        $meeting->formatted_address .= ' ' . $meeting->postal_code;
                    }
                    if (!empty($meeting->country)) {
                        $meeting->formatted_address .= ', ' . $meeting->country;
                    }
                }
            }

            return $meeting;
        })->filter(function ($meeting) use ($strings, $language, $type) {
            //validate day
            if (!isset($meeting->day) || !array_key_exists($language, $strings) || !array_key_exists($meeting->day, $strings[$language]['days'])) {
                return false;
            }

            //validate time
            if (empty($meeting->time) || strlen($meeting->time) !== 5) {
                return false;
            }

            //No Temporarily Closed meetings
            if (in_array('TC', $meeting->types)) {
                return false;
            }

            //filter
            if ($type && !in_array($type, $meeting->types)) {
                return false;
            }

            //validate address
            if (!empty($meeting->coordinates)) {
                if (substr_count($meeting->coordinates, ',') > 1) {
                    return false;
                }
            } elseif (!empty($meeting->approximate)) {
                if ($meeting->approximate === 'yes') {
                    return false;
                }
            } elseif (empty($meeting->address) && (empty($meeting->formatted_address) || substr_count($meeting->formatted_address, ', ') !== 3)) {
                return false;
            }

            return true;
        })->map(function ($meeting) use ($strings, $language, $type, $types, $options) {

            //empty meeting name?
            if (empty($meeting->name)) {
                $meeting->name = $strings[$language]['no_name'];
            }

            //make day weekday
            $meeting->day_formatted = $strings[$language]['days'][$meeting->day];

            //format time (24-hour or 12-hour)
            $use24hr = in_array('time_24hr', $options);

            if ($meeting->time === '12:00') {
                $meeting->time_formatted = $use24hr ? '12:00' : $strings[$language]['noon'];
            } elseif ($meeting->time === '00:00' || $meeting->time === '23:59') {
                $meeting->time_formatted = $use24hr ? '00:00' : $strings[$language]['midnight'];
            } elseif (substr($meeting->time, -3) === ':00') {
                $meeting->time_formatted = $use24hr
                    ? date('H:i', strtotime($meeting->time))
                    : date('g a', strtotime($meeting->time));
            } else {
                $meeting->time_formatted = $use24hr
                    ? date('H:i', strtotime($meeting->time))
                    : date('g:i a', strtotime($meeting->time));
            }

            //make address
            if (in_array('long_address', $options)) {
                $meeting->address = $meeting->formatted_address;
            } elseif (empty($meeting->address)) {
                $meeting->address = explode(',', $meeting->formatted_address)[0];
            }

            if (
                empty($meeting->location) ||
                $meeting->location === $meeting->address ||
                (!empty($meeting->formatted_address) && $meeting->location === $meeting->formatted_address)
            ) {
                $meeting->location = null;
            }

            //region(s)
            if (!empty($meeting->regions)) {
                if (is_string($meeting->regions)) {
                    $meeting->regions = array_map('trim', explode('>', $meeting->regions));
                }
                $meeting->regions_formatted = implode(': ', $meeting->regions);
            } elseif (!empty($meeting->city)) {
                $meeting->regions_formatted = $meeting->city;
                if (!empty($meeting->state)) {
                    $meeting->regions_formatted .= ', ' . $meeting->state;
                }
            } else {
                $meeting->regions_formatted = '';
            }

            //sort types for readability
            $meeting->types = array_filter(array_map(function ($type) {
                if ($type === '12x12') return $type;
                return strtoupper($type);
            }, $meeting->types), function ($type) use ($types) {
                return array_key_exists($type, $types);
            });

            if ($type) {
                $meeting->types = array_filter($meeting->types, function ($thistype) use ($type) {
                    return $thistype !== $type;
                });
            }

            sort($meeting->types);

            return $meeting;
        });

        // Filter by selected regions (if provided)
        // Selecting a parent region includes all sub-regions
        $selectedRegions = request('regions', []);
        if (!empty($selectedRegions)) {
            $meetings = $meetings->filter(function ($meeting) use ($selectedRegions) {
                foreach ($selectedRegions as $selected) {
                    // Exact match or is a sub-region (starts with selected + ': ')
                    if ($meeting->regions_formatted === $selected ||
                        str_starts_with($meeting->regions_formatted, $selected . ': ')) {
                        return true;
                    }
                }

                return false;
            });
        }

        if ($group_by === 'region-day') {
            $meetings = $meetings->sortBy('time')
                ->sortBy('day')
                ->sortBy('regions_formatted', SORT_NATURAL | SORT_FLAG_CASE);
        } elseif ($group_by === 'day-region') {
            $meetings = $meetings->sortBy('time')
                ->sortBy('regions_formatted', SORT_NATURAL | SORT_FLAG_CASE)
                ->sortBy('day');
        } else {
            $meetings = $meetings->sortBy('time')
                ->sortBy('day');
        }

        $types_in_use = array_unique($meetings->pluck('types')->reduce(function ($carry, $item) {
            return is_array($item) ? array_merge($carry, $item) : $carry;
        }, []));

        sort($types_in_use);

        $regions = [];

        $days = $meetings->groupBy('day_formatted');

        if ($group_by === 'day-region') {
            $days = $days->transform(function ($meetings) {
                return $meetings->groupBy('regions_formatted');
            });
        } elseif ($group_by === 'region-day') {
            $regions = $meetings->groupBy('regions_formatted')->transform(function ($meetings) {
                return $meetings->groupBy('day_formatted');
            });
        } else {
            $days = $meetings->groupBy('day_formatted');
        }

        // Base view data shared across all chunks
        $baseViewData = compact('language', 'font', 'font_size', 'numbering', 'group_by', 'types_in_use', 'types', 'options', 'meeting_types_heading');

        // Debugging — single render, no chunking
        if ($debug) {
            return view('pdf', array_merge($baseViewData, compact('days', 'regions')));
        }

        // Determine top-level groups for chunking
        $topLevelGroups = ($group_by === 'region-day') ? $regions : $days;
        $meetingCount = $meetings->count();

        $this->usage->meetings(
            $meetingCount,
            $meetings->pluck('regions_formatted')->filter()->unique()->count(),
            $meetingCount > 500
        );

        // Small feed fast path — skip chunking overhead for ≤500 meetings
        if ($meetingCount <= 500) {
            $viewData = array_merge($baseViewData, compact('days', 'regions'));
            $pdf = PDF::loadView('pdf', $viewData)
                ->setPaper([0, 0, $width, $height]);

            if ($covers['front'] === null && $covers['back'] === null) {
                return ($stream) ? $pdf->stream() : $pdf->download($pdf_name);
            }

            $insideFile = $this->makeTempFile('pdf_inside_');
            try {
                file_put_contents($insideFile, $pdf->output());
                unset($pdf);
                $mergedPdf = $this->mergePdfFiles(array_values(array_filter([$covers['front'], $insideFile, $covers['back']])));
            } finally {
                $this->deleteTempFile($insideFile);
            }

            return $this->pdfResponse($mergedPdf, $pdf_name, $stream);
        }

        // Build chunk data arrays from the grouped collections, then free all
        // meeting data so dompdf has maximum memory available for rendering.
        $chunks = [];
        $chunkIndex = 0;
        foreach ($topLevelGroups as $groupKey => $groupData) {
            $chunks[] = [
                'group_key' => $groupKey,
                'group_data' => $groupData->toArray(),
                'show_legend' => ($chunkIndex === 0 && in_array('legend', $options)),
            ];
            $chunkIndex++;
        }

        // Free all meeting data — no longer needed after extracting chunk arrays
        unset($meetings, $days, $regions, $topLevelGroups);
        gc_collect_cycles();

        // Chunked rendering — render each group separately, write to temp files
        $pageOffset = ($numbering !== false) ? (int) $numbering : false;
        $chunkFiles = [];

        try {
            foreach ($chunks as $index => $chunkInfo) {
                if ($group_by === 'region-day') {
                    $chunkDays = collect();
                    $chunkRegions = collect([$chunkInfo['group_key'] => collect($chunkInfo['group_data'])->map(fn($items) => collect($items))]);
                } elseif ($group_by === 'day-region') {
                    $chunkDays = collect([$chunkInfo['group_key'] => collect($chunkInfo['group_data'])->map(fn($items) => collect($items))]);
                    $chunkRegions = collect();
                } else {
                    $chunkDays = collect([$chunkInfo['group_key'] => collect($chunkInfo['group_data'])]);
                    $chunkRegions = collect();
                }

                $chunkViewData = array_merge($baseViewData, [
                    'days' => $chunkDays,
                    'regions' => $chunkRegions,
                    'show_legend' => $chunkInfo['show_legend'],
                    'page_start' => ($pageOffset !== false) ? $pageOffset - 1 : 0,
                ]);

                $chunk = PDF::loadView('pdf', $chunkViewData)
                    ->setPaper([0, 0, $width, $height]);
                $chunk->render();

                $pageCount = $chunk->getDomPDF()->getCanvas()->get_page_count();
                if ($pageOffset !== false) {
                    $pageOffset += $pageCount;
                }

                // Write to temp file immediately instead of accumulating in memory
                $tmpFile = $this->makeTempFile('pdf_chunk_');
                file_put_contents($tmpFile, $chunk->output());
                $chunkFiles[] = $tmpFile;

                unset($chunk, $chunkDays, $chunkRegions, $chunkViewData);
                $chunks[$index] = null; // free chunk data
                gc_collect_cycles();
            }
            unset($chunks);

            $mergedPdf = $this->mergePdfFiles(array_values(array_filter([$covers['front'], ...$chunkFiles, $covers['back']])));
        } finally {
            foreach ($chunkFiles as $tmpFile) {
                $this->deleteTempFile($tmpFile);
            }
        }

        return $this->pdfResponse($mergedPdf, $pdf_name, $stream);
    }
}
