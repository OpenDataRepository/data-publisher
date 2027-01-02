<?php

namespace ODR\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * A KernelBrowser for ODR: some controllers read $_POST or $_SERVER['CONTENT_TYPE'] directly, which
 * an in-process request never fills.  This fills them around each request and restores them after.
 * (php://input cannot be faked: endpoints that read it have to be tested over real HTTP.)
 */
class OdrKernelBrowser extends KernelBrowser
{
    protected function doRequest(object $request): \Symfony\Component\HttpFoundation\Response
    {
        $saved_post = $_POST;
        $had_ct = array_key_exists('CONTENT_TYPE', $_SERVER);
        $saved_ct = $_SERVER['CONTENT_TYPE'] ?? null;

        try {
            $_POST = $request->getMethod() === 'GET' ? array() : $request->request->all();
            $ct = $request->headers->get('CONTENT_TYPE');
            if ($ct !== null)
                $_SERVER['CONTENT_TYPE'] = $ct;
            else
                unset($_SERVER['CONTENT_TYPE']);

            return parent::doRequest($request);
        }
        finally {
            $_POST = $saved_post;
            if ($had_ct)
                $_SERVER['CONTENT_TYPE'] = $saved_ct;
            else
                unset($_SERVER['CONTENT_TYPE']);
        }
    }
}
