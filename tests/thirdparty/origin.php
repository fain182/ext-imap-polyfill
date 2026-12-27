<?php

// Refuses to run a suite that would not test the checkout.

if (extension_loaded('imap')) {
    fwrite(STDERR, "ext-imap is loaded.\n");
    exit(1);
}

require '/work/vendor/autoload.php';

$origin = (new ReflectionFunction('imap_open'))->getFileName();
if ($origin !== '/polyfill/src/functions.php') {
    fwrite(STDERR, "imap_open() comes from $origin, not from the checkout.\n");
    exit(1);
}
