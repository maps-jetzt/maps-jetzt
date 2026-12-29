<?php declare(strict_types=1);

namespace App\Command;

use App\Service\Tiles\UpstreamTemplate;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Gehört in den Cron (stündlich): OpenFreeMap wechselt die Kachel-Vorlage mit
 * jedem neuen Stand, und der Spiegel leitet nur mit einer frischen Vorlage um.
 */
#[AsCommand(
    name: 'app:tiles:upstream',
    description: 'Fetch the current OpenFreeMap tile URL template used for redirects',
)]
class TilesUpstreamCommand extends Command
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly UpstreamTemplate $upstream,
        #[Autowire('%tiles.upstream_tilejson%')]
        private readonly string $tileJsonUrl,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $tileJson = $this->httpClient->request('GET', $this->tileJsonUrl, [
                'headers' => ['User-Agent' => 'maps.jetzt tile mirror (+https://maps.jetzt/)'],
                'timeout' => 10,
                'max_duration' => 20,
            ])->toArray();

            $template = $tileJson['tiles'][0] ?? null;
            $this->upstream->store(\is_string($template) ? $template : '');
        } catch (ExceptionInterface|\InvalidArgumentException|\RuntimeException $exception) {
            // Die bisherige Vorlage bleibt liegen und gilt weiter, bis ihre TTL abläuft.
            $output->writeln(\sprintf('<error>Could not fetch the template from %s: %s</error>', $this->tileJsonUrl, $exception->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln("<info>$template</info>");

        return Command::SUCCESS;
    }
}
