<?php
/*
 * "Have the broadcast messages changed?" without a database query.
 * A small file holds a value that changes on every save in Maintenance > Broadcast Messages.
 * The popup (broadcast/myBroadcasts.php?since=<stamp>) polls often: while the value is the
 * one it has, the answer comes from this file alone. A missing file (server restart) gives
 * "0", and the popup simply loads once more.
 * Same folder as the active-session files (config/session.php).
 */

function bcStampFile(): string
{
    return rtrim(sys_get_temp_dir(), '/') . '/sdlhub_broadcast_stamp';
}

function bcStamp(): string
{
    $v = @file_get_contents(bcStampFile());
    return ($v === false || trim($v) === '') ? '0' : trim($v);
}

/* After a broadcast is added or changed: everyone's next check loads the messages. */
function bcTouchStamp(): void
{
    @file_put_contents(bcStampFile(), str_replace('.', '', sprintf('%.6F', microtime(true))), LOCK_EX);
}
