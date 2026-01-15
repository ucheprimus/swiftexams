<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\ExcelImportService;

class CreateCandidateTemplate extends Command
{
    protected $signature = 'candidates:create-template';
    protected $description = 'Create CSV template for candidate import';

    protected $excelImportService;

    public function __construct(ExcelImportService $excelImportService)
    {
        parent::__construct();
        $this->excelImportService = $excelImportService;
    }

    public function handle()
    {
        $this->info('Creating candidate import template...');
        
        try {
            $path = $this->excelImportService->createTemplate();
            $this->info('Template created successfully at: ' . $path);
            $this->info('You can download it via: /api/candidates/template');
        } catch (\Exception $e) {
            $this->error('Failed to create template: ' . $e->getMessage());
        }
    }
}