<?php

namespace App\Jobs;

/**
 * Former name of SendPush. Kept only so jobs queued before the rename still
 * deserialize and run; remove once the push lane has drained after deploy.
 */
class SendExpoPush extends SendPush {}
