<?php
/*
 * Login captcha: a small sum to solve, kept in the PHP session (no external service).
 * The answer is single use: it is cleared on every check, right or wrong,
 * so each login attempt needs a new image.
 */

const CAPTCHA_TTL = 300; // seconds

/**
 * Creates a new sum ("11 + 23 =" or "45 - 12 =") in the session, keeps its answer,
 * and returns the sum as a PNG data URI. Drawn as a picture so bots can't read it from the page.
 */
function captchaCreateImage(): string
{
    $a = random_int(10, 49);
    $b = random_int(1, 49);
    if (random_int(0, 1) === 1) {
        if ($b > $a) [$a, $b] = [$b, $a];   // never a negative answer
        $text = "{$a} - {$b} =";
        $answer = $a - $b;
    } else {
        $text = "{$a} + {$b} =";
        $answer = $a + $b;
    }

    $_SESSION['captcha_code'] = (string)$answer;
    $_SESSION['captcha_expires'] = time() + CAPTCHA_TTL;

    // Drawn small with the built-in font, then enlarged: no font file needed on the server.
    $smallW = 92;
    $smallH = 24;
    $small = imagecreatetruecolor($smallW, $smallH);
    imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));

    $x = 5;
    foreach (str_split($text) as $ch) {
        if ($ch === ' ') { $x += 5; continue; }
        $color = imagecolorallocate($small, random_int(10, 90), random_int(10, 90), random_int(60, 140));
        imagestring($small, 5, $x, random_int(4, 5), $ch, $color);
        $x += 9;
    }

    $w = 184;
    $h = 48;
    $img = imagecreatetruecolor($w, $h);
    imagecopyresampled($img, $small, 0, 0, 0, 0, $w, $h, $smallW, $smallH);
    imagedestroy($small);

    // Light noise lines and dots, kept faint so the numbers stay easy to read.
    for ($i = 0; $i < 4; $i++) {
        $c = imagecolorallocate($img, random_int(150, 210), random_int(150, 210), random_int(150, 210));
        imagesetthickness($img, 1);
        imageline($img, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $c);
    }
    for ($i = 0; $i < 200; $i++) {
        $c = imagecolorallocate($img, random_int(120, 230), random_int(120, 230), random_int(120, 230));
        imagesetpixel($img, random_int(0, $w - 1), random_int(0, $h - 1), $c);
    }

    ob_start();
    imagepng($img);
    $png = ob_get_clean();
    imagedestroy($img);

    return 'data:image/png;base64,' . base64_encode($png);
}

/**
 * Checks the entered answer against the session and clears it.
 * Returns "" when correct, otherwise the message to show.
 */
function captchaVerify(string $input): string
{
    $expected = $_SESSION['captcha_code'] ?? '';
    $expires = (int)($_SESSION['captcha_expires'] ?? 0);
    unset($_SESSION['captcha_code'], $_SESSION['captcha_expires']);

    // Digits only ("34", " 34 "); anything else is simply wrong.
    $input = trim($input);

    if ($input === '') {
        return 'Please enter the answer to the sum.';
    }
    if ($expected === '' || time() > $expires) {
        return 'The sum has expired. Please answer the new one.';
    }
    if (!ctype_digit($input) || !hash_equals($expected, (string)(int)$input)) {
        return 'The answer to the sum is incorrect. Please try again.';
    }
    return '';
}
