<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class OfficePdfConverter
{
    public function available(): bool
    {
        return is_file(config('filer.office_binary'))
            && (! app()->isProduction() || PHP_OS_FAMILY === 'Linux')
            && (PHP_OS_FAMILY !== 'Linux' || (is_file(config('filer.office_sandbox')) && is_file('/usr/bin/prlimit')));
    }

    public function convert(string $workspace, string $extension): string
    {
        File::ensureDirectoryExists($workspace.'/profile/user', 0700);
        File::put($workspace.'/profile/user/registrymodifications.xcu', '<?xml version="1.0" encoding="UTF-8"?><oor:items xmlns:oor="http://openoffice.org/2001/registry"><item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="MacroSecurityLevel" oor:op="fuse"><value>3</value></prop></item><item oor:path="/org.openoffice.Office.Calc/Content/Update"><prop oor:name="Link" oor:op="fuse"><value>0</value></prop></item></oor:items>');
        $directory = str_replace('\\', '/', $workspace);
        $prefix = [];
        if (PHP_OS_FAMILY === 'Linux') {
            $prefix = ['/usr/bin/prlimit', '--as=2147483648', '--fsize=67108864', '--cpu=50', '--',
                config('filer.office_sandbox'), '--unshare-all', '--die-with-parent', '--new-session',
                '--clearenv', '--setenv', 'HOME', '/work', '--setenv', 'PATH', '/usr/bin:/bin',
                '--setenv', 'LANG', 'C.UTF-8', '--ro-bind', '/usr', '/usr'];
            foreach (['/lib', '/lib64', '/bin', '/etc/fonts', '/etc/ld.so.cache', '/etc/libreoffice'] as $path) {
                if (file_exists($path)) {
                    array_push($prefix, '--ro-bind', $path, $path);
                }
            }
            array_push($prefix, '--proc', '/proc', '--dev', '/dev', '--tmpfs', '/tmp', '--bind', $directory, '/work', '--chdir', '/work', '--');
            $directory = '/work';
        }
        $profileUri = 'file://'.(str_starts_with($directory, '/') ? '' : '/').str_replace(' ', '%20', $directory).'/profile';
        $filter = in_array($extension, ['xls', 'xlsx', 'ods'], true)
            ? 'pdf:calc_pdf_Export:{"SinglePageSheets":{"type":"boolean","value":"true"}}'
            : 'pdf:writer_pdf_Export';
        $command = [...$prefix, config('filer.office_binary'), '-env:UserInstallation='.$profileUri,
            '--headless', '--nologo', '--nodefault', '--norestore', '--convert-to', $filter,
            '--outdir', $directory, $directory.'/source.'.$extension];
        $result = Process::path($workspace)->timeout(50)->run($command);
        $pdf = $workspace.'/source.pdf';
        if (! $result->successful() || ! is_file($pdf) || filesize($pdf) > config('filer.preview_max_bytes')) {
            throw new RuntimeException('Office conversion failed or exceeded preview limit.');
        }
        $stream = fopen($pdf, 'rb');
        $signature = is_resource($stream) ? fread($stream, 5) : '';
        if (is_resource($stream)) {
            fclose($stream);
        }
        if ($signature !== '%PDF-') {
            throw new RuntimeException('Invalid preview output.');
        }

        return $pdf;
    }
}
