<?php
/*
 * Login captcha: a small sum to solve, kept in the PHP session (no external service).
 * The answer is single use: it is cleared on every check, right or wrong,
 * so each login attempt needs a new image.
 */

const CAPTCHA_TTL = 300; // seconds

/* Bright, readable colours; each character gets one (no two neighbours alike). */
const CAPTCHA_COLORS = [
    [142, 68, 173],   // purple
    [230, 126, 34],   // orange
    [192, 57, 43],    // red
    [41, 128, 185],   // blue
    [39, 174, 96],    // green
    [211, 84, 0],     // dark orange
    [155, 89, 182],   // violet
];

/* First bold TrueType font found on the server, or null (then the built-in font is used). */
function captchaFont(): ?string
{
    if (!function_exists('imagettftext')) return null;
    foreach ([
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/truetype/liberation2/LiberationSans-Bold.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        '/usr/share/fonts/liberation-sans/LiberationSans-Bold.ttf',
    ] as $f) {
        if (is_readable($f)) return $f;
    }
    return null;
}

/* Draws the sum: each character in its own colour, slightly tilted, over faint noise. */
function captchaDraw(string $text)
{
    $w = 184;
    $h = 48;
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));

    // Faint noise first, so it sits behind the characters.
    for ($i = 0; $i < 4; $i++) {
        $c = imagecolorallocate($img, random_int(170, 220), random_int(170, 220), random_int(170, 220));
        imageline($img, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $c);
    }
    for ($i = 0; $i < 160; $i++) {
        $c = imagecolorallocate($img, random_int(150, 235), random_int(150, 235), random_int(150, 235));
        imagesetpixel($img, random_int(0, $w - 1), random_int(0, $h - 1), $c);
    }

    $chars = str_split($text);
    $last = -1;
    $pickColor = function () use ($img, &$last) {
        do { $i = random_int(0, count(CAPTCHA_COLORS) - 1); } while ($i === $last);
        $last = $i;
        [$r, $g, $b] = CAPTCHA_COLORS[$i];
        return imagecolorallocate($img, $r, $g, $b);
    };

    $font = captchaFont();
    if ($font) {
        $size = 20;
        // Measure, then centre the whole sum.
        $widths = [];
        foreach ($chars as $ch) {
            if ($ch === ' ') { $widths[] = 7; continue; }
            $box = imagettfbbox($size, 0, $font, $ch);
            $widths[] = abs($box[2] - $box[0]) + 3;
        }
        $x = (int)max(4, ($w - array_sum($widths)) / 2);
        foreach ($chars as $i => $ch) {
            if ($ch !== ' ') {
                imagettftext($img, $size, random_int(-12, 12), $x, random_int(32, 36), $pickColor(), $font, $ch);
            }
            $x += $widths[$i];
        }
        return $img;
    }

    // No TrueType font: built-in font drawn small, then enlarged.
    $small = imagecreatetruecolor(92, 24);
    $white = imagecolorallocate($small, 255, 255, 255);
    imagefill($small, 0, 0, $white);
    imagecolortransparent($small, $white);
    $x = 5;
    foreach ($chars as $ch) {
        if ($ch === ' ') { $x += 5; continue; }
        do { $ci = random_int(0, count(CAPTCHA_COLORS) - 1); } while ($ci === $last);
        $last = $ci;
        [$r, $g, $b] = CAPTCHA_COLORS[$ci];
        imagestring($small, 5, $x, random_int(4, 5), $ch, imagecolorallocate($small, $r, $g, $b));
        $x += 9;
    }
    imagecopyresampled($img, $small, 0, 0, 0, 0, $w, $h, 92, 24);
    imagedestroy($small);
    return $img;
}

/**
 * Creates a new sum of single digits ("4 + 3 =" or "8 - 5 =") in the session, keeps its answer,
 * and returns the sum as a PNG data URI. Drawn as a picture so bots can't read it from the page.
 */
function captchaCreateImage(): string
{
    // One digit each, so everyone can work it out at a glance.
    $a = random_int(1, 9);
    $b = random_int(1, 9);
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

    $img = captchaDraw($text);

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
