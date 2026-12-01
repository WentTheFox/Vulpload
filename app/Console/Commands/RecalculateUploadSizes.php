<?php

namespace App\Console\Commands;

use App\Models\Upload;
use Illuminate\Console\Command;

class RecalculateUploadSizes extends Command
{
    protected $signature = 'upload:recalculate';

    protected $description = 'Recalculate the stored sizes of uploaded files from what is on disk';

    public function handle(): int
    {
        $count = 0;
        $bytes = 0;
        $this->withProgressBar(Upload::query()->cursor(), function (Upload $upload) use (&$count, &$bytes) {
            $upload->calculateFileSizes();
            $upload->save();
            $count++;
            $bytes += $upload->size;
        });
        $this->newLine();
        $this->info("Recalculated $count upload(s), $bytes bytes in total.");

        return self::SUCCESS;
    }
}
