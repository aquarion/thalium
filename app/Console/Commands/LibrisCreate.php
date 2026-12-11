<?php

namespace App\Console\Commands;

use App\Libris\LibrisInterface;
use Illuminate\Console\Command;

class LibrisCreate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'libris:index:create';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create/Update the Libris index and its mapping';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

    }// end __construct()

    /**
     * Execute the console command.
     */
    public function handle(LibrisInterface $libris): int
    {
        $indexer = $libris->getIndexer();
        $indexer->updateIndex();
        $this->info('Successfully created/updated index');

        return 0;

    }// end handle()

}// end class
