<?php

namespace Stoffelio\BambooConnector\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller as BaseController;
use Statamic\View\View;

abstract class Controller extends BaseController
{
    /**
     * Rendered through Statamic rather than as a view of its own, so the page is a page of
     * the site: the layout, the header, the footer and everything in the cascade, with
     * only the middle of it coming from here.
     *
     * @param  array<string, mixed>  $data
     */
    protected function page(string $template, string $layout, array $data, int $status = 200): Response
    {
        $html = (new View)
            ->template($template)
            ->layout($layout)
            ->with($data)
            ->render();

        return response($html, $status)
            // A token in the path otherwise leaks to every third-party origin the page
            // loads — a font, a captcha — through the Referer header.
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private');
    }
}
