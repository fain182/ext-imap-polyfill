<?php

// Webklex calls the imap_* functions only where extension_loaded('imap') says
// so, which is false with a polyfill: without these its suite would test the
// library's own fallbacks. Its calls are unqualified, so a function of the
// same name in its namespace answers them.

namespace Webklex\PHPIMAP {
    function extension_loaded(string $extension): bool
    {
        return $extension === 'imap' || \extension_loaded($extension);
    }
}

namespace Webklex\PHPIMAP\Decoder {
    function extension_loaded(string $extension): bool
    {
        return \Webklex\PHPIMAP\extension_loaded($extension);
    }
}
