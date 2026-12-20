<?php

declare(strict_types=1);

namespace Studio;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

final class RemoteBuild
{
    private const FORMATS = ['linux'=>'zip', 'windows'=>'zip', 'macos'=>'zip', 'ios'=>'zip',
        'ipa'=>'ipa', 'android'=>'apk', 'aab'=>'aab'];

    public static function format(string $argument, array $profile): string
    {
        [$provider, $target] = array_pad(explode(':', $argument, 2), 2, '');
        if ($provider !== 'github' || !isset(self::FORMATS[$target])) {
            throw new InvalidArgumentException('Unknown build provider or target.');
        }
        if (!$profile['repository'] || str_contains($profile['repository'], '..') || str_ends_with($profile['repository'], '/.')) {
            throw new InvalidArgumentException('Set owner/repository in Project settings → GitHub.');
        }
        return self::FORMATS[$target];
    }

    public static function install(string $project): void
    {
        $dir = realpath($project);
        if (!$dir) {
            throw new InvalidArgumentException('Missing project folder.');
        }
        foreach (['.github', 'workflows'] as $part) {
            $dir .= DIRECTORY_SEPARATOR.$part;
            if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0755)) || realpath($dir) !== $dir) {
                throw new InvalidArgumentException('Cannot create a local .github/workflows directory.');
            }
        }
        $content = file_get_contents(dirname(__DIR__).'/templates/surface-build.yml');
        $path = "$dir/surface-build.yml";
        $file = @fopen($path, 'xb');
        if (!$file) {
            throw new InvalidArgumentException('Cannot create surface-build.yml. Existing workflows are never overwritten.');
        }
        $written = fwrite($file, $content);
        fclose($file);
        if ($written !== strlen($content)) {
            unlink($path);
            throw new InvalidArgumentException('Could not write the workflow.');
        }
    }

    private static function command(array $args, string $cwd, ?string $input = null): string
    {
        $process = new Process($args, $cwd, ['GH_TOKEN'=>getenv('GH_TOKEN'), 'GH_PROMPT_DISABLED'=>'1',
            'GH_HOST'=>'github.com', 'GH_DEBUG'=>false] + Release::withoutSecrets(), $input, 300);
        if ($process->run() !== 0) {
            throw new RuntimeException('Remote build request failed. '.substr(trim($process->getErrorOutput()), 0, 500));
        }
        return trim($process->getOutput());
    }

    public static function run(array $profile, string $argument, string $work, string $output): void
    {
        $ext = self::format($argument, $profile);
        [$provider,$target] = explode(':', $argument);
        $repo = $profile['repository'];
        $branch = $profile['branch'];
        $inputs = ['target'=>$target, 'profile'=>$profile['mode'], 'app_id'=>$profile['appId'],
            'version'=>$profile['version'], 'code'=>$profile['code'], 'label'=>$profile['label']];
        $payload = ['ref'=>$branch, 'inputs'=>$inputs];
        echo "$provider · $repo @ $branch · $target\n";
        $state = self::command(['gh','api',"repos/$repo/actions/workflows/surface-build.yml",'--jq','.state'], $work);
        if ($state !== 'active') {
            throw new RuntimeException('Enable surface-build.yml in GitHub Actions.');
        }
        $response = self::command(['gh','api','--method','POST',"repos/$repo/actions/workflows/surface-build.yml/dispatches",
            '-H','X-GitHub-Api-Version: 2026-03-10','--input','-'], $work, json_encode($payload, JSON_THROW_ON_ERROR));
        $id = json_decode($response, true)['workflow_run_id'] ?? null;
        if (!is_int($id) || $id < 1) {
            throw new RuntimeException('No run ID returned. Check GitHub Actions before retrying.');
        }
        echo "https://github.com/$repo/actions/runs/$id\nStopping Studio tracking does not stop the GitHub runner.\n";
        $deadline = time() + 7200;
        $previous = '';
        do {
            $json = self::command(['gh','run','view',(string)$id,'-R',$repo,'--json','status,conclusion,headSha,headBranch'], $work);
            $run = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (($run['headBranch'] ?? '') !== $branch) {
                throw new RuntimeException('Unexpected GitHub branch.');
            }
            if ($run['status'] !== $previous) {
                $previous = $run['status'];
                echo "{$run['headSha']} · $previous\n";
            }
            if ($previous === 'completed') {
                if ($run['conclusion'] !== 'success') {
                    throw new RuntimeException("GitHub Actions: {$run['conclusion']}. See the run link above.");
                }
                $dir = "$work/download";
                self::command(['gh','run','download',(string)$id,'-R',$repo,'-n',"surface-$target",'-D',$dir], $work);
                $file = "$dir/Application.$ext";
                if (!is_file($file) || is_link($file) || !filesize($file) || file_get_contents($file, length: 2) !== 'PK') {
                    throw new RuntimeException("Missing or invalid Application.$ext artifact.");
                }
                if (!rename($file, $output)) {
                    throw new RuntimeException('Could not save the downloaded artifact.');
                }
                echo "Downloaded Application.$ext\n";
                return;
            }
            sleep(12);
        } while (time() < $deadline);
        throw new RuntimeException('Tracking timed out. Check the run on GitHub.');
    }
}
