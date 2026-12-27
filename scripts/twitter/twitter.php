<?php
namespace scripts\twitter;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Carbon\Carbon;
use Amp\Http\Client\Response;
use Amp\TimeoutCancellation;
use Crell\Tukio\OrderedProviderInterface;
use scripts\linktitles\UrlEvent;
use scripts\script_base;
use simplehtmldom\HtmlDocument;

class twitter extends script_base {
    private const LAST_EDITED_PREFIX = 'Last edited ';

    public function setEventProvider(OrderedProviderInterface $eventProvider): void
    {
        $eventProvider->addListener($this->handleEvents(...));
    }

    /**
     * Parse the plaintext of nitter's p.tweet-published element.
     * Nitter renders edited tweets as "Last edited <date>" instead of a
     * plain publish date, so strip that prefix before handing it to Carbon.
     *
     * @return array{0: Carbon, 1: bool} the parsed date and whether the tweet was edited
     */
    public static function parsePublished(string $published): array
    {
        $edited = str_starts_with($published, self::LAST_EDITED_PREFIX);
        if ($edited) {
            $published = substr($published, strlen(self::LAST_EDITED_PREFIX));
        }
        $published = str_replace("· ", "", $published);
        return [Carbon::createFromTimeString($published, 'utc'), $edited];
    }

    function handleEvents(UrlEvent $event): void
    {
        if ($event->handled)
            return;
        if(!preg_match("@^https?://(?:mobile\.)?(?:twitter|x|xcancel)\.com/([^/]+)/status/(\d+).*$@i", $event->url, $m))
            return;
        $user = $m[1];
        $id = $m[2];
        $event->addFuture(\Amp\async(function() use ($event, $id, $user) {
            global $config;
            if (!isset($config['nitters'])) {
                return;
            }
            try {
                $client = HttpClientBuilder::buildDefault();
                $nitters = $config['nitters'];
                $nitters = array_map(fn ($it) => "{$it}$user/status/$id", $nitters);
                $responses = [];
                foreach ($nitters as $nitter) {
                    $r = new Request($nitter);
                    $r->setTransferTimeout(5);
                    $responses[] = \Amp\async(fn() => $client->request($r, new TimeoutCancellation(5)));;
                }
                $this->logger->info("starting requests...");
                [$fails, $responses] = \Amp\Future\awaitAll($responses);
                $this->logger->info(count($responses) . " requests finished, " . count($fails) . " failed/timedout");
                $success = [];
                foreach($responses as $r) {
                    /** @var Response $r */
                    if($r->getStatus() == 200) {
                        $this->logger->info("200 from {$r->getOriginalRequest()->getUri()}");
                        $success[] = $r;
                    } else {
                        $this->logger->info("failure code {$r->getStatus()} from {$r->getOriginalRequest()->getUri()}");
                    }
                }
                if(count($success) == 0) {
                    $this->logger->notice("no nitters returned 200 OK");
                    return;
                }
                /** @var Response $response */
                $response = array_pop($success);
                $this->logger->info("processing 200 response from " .  $response->getOriginalRequest()->getUri());
                $body = $response->getBody()->buffer();
                
                $html = new HtmlDocument();
                $html->load($body);
                $mainTweet = $html->find("div.main-tweet", 0);
                if ($mainTweet === null) {
                    $this->logger->notice("couldn't find main tweet container");
                    return;
                }
                $text = $mainTweet->find("div.tweet-content", 0)?->plaintext;
                if($text === null) {
                    $this->logger->notice("couldnt understand response");
                    return;
                }
                [$date, $edited] = self::parsePublished($mainTweet->find("p.tweet-published", 0)->plaintext);
                $ago = $date->shortRelativeToNowDiffForHumans(null, 3);
                $like_count = $mainTweet->find('span.icon-heart', 0)->parent()->plaintext;
                $reply_count = $mainTweet->find('span.icon-comment', 0)->parent()->plaintext;

                $event->reply("[X.com] $ago $user tweeted: $text" . ($edited ? " (edited)" : "") . " | {$like_count} likes, {$reply_count} replies");
            } catch (\Exception $e) {
                echo "X.com exception {$e->getMessage()}\n";
                return;
            }
        }));
    }
}
