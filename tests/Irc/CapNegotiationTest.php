<?php
namespace Tests\Irc;

use Irc\Client;
use Irc\Event\Event;
use Irc\Event\MessageEvent;
use Irc\Message;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../library/Irc/Consts.php';

/**
 * Captures emitted events instead of dispatching them to subscribers, so
 * handleMessage() can be driven directly with crafted raw IRC lines.
 * Named distinctly from the other harnesses so all harness files can be
 * loaded in the same suite run.
 */
final class CapNegTestHarness extends Client
{
    /** @var array<string, Event> */
    public array $emitted = [];

    public function exposeHandleMessage(MessageEvent $e): void
    {
        $this->handleMessage($e);
    }

    public function emit(string $event, ?Event $args = null): static
    {
        // mirror EventEmitter::emit() semantics minus callback dispatch:
        // canonical first name from a possible comma-separated event list
        $name = trim(explode(',', $event)[0]);
        if ($args === null) {
            $args = new class(time(), $name, $this) extends Event {};
        }
        $args->event = $name;
        $this->emitted[$name] = $args;
        return $this;
    }
}

/**
 * Issue #134: CAP LS negotiation must always end with CAP END, and IRCv3.2
 * multiline LS lists (LS * continuations) must be accumulated until the
 * final line before any REQ fires. A CAP-speaking ircd that advertises
 * none of our caps used to leave the negotiation open — registration
 * stalls (no 001) because modern ircds wait for CAP END.
 */
class CapNegotiationTest extends TestCase
{
    private CapNegTestHarness $client;

    protected function setUp(): void
    {
        $this->client = new CapNegTestHarness('testbot', 'irc.old.example', new Logger('test'), '6667', '0', false);
        $this->client->isConnected = true;
    }

    private function feed(string $raw): void
    {
        $message = Message::parse($raw);
        $this->assertNotNull($message, "failed to parse: $raw");
        $this->client->exposeHandleMessage(new MessageEvent(
            time: time(), event: 'message', sender: $this->client, message: $message, raw: $raw
        ));
    }

    private function countSent(string $line): int
    {
        return count(array_keys($this->client->sendQ, $line, true));
    }

    public function test_cap_ls_with_no_matching_caps_still_sends_cap_end(): void
    {
        // THE stall from #134: nothing to REQ, so END never went out and
        // the ircd held registration open forever
        $this->feed(':srv CAP * LS :away-notify chghost server-time');

        $this->assertSame(0, $this->countSent("CAP REQ :multi-prefix\r\n"), 'multi-prefix must not be requested');
        $this->assertSame(0, $this->countSent("CAP REQ :account-tag\r\n"), 'account-tag must not be requested');
        $this->assertSame(0, $this->countSent("CAP REQ :extended-join\r\n"), 'extended-join must not be requested');
        $this->assertSame(0, $this->countSent("CAP REQ :sasl\r\n"), 'sasl must not be requested when not configured');
        $this->assertSame(1, $this->countSent("CAP END\r\n"), 'CAP END must be sent even with zero REQs — ircds hold registration open without it');
    }

    public function test_cap_ls_with_empty_list_still_sends_cap_end(): void
    {
        // a CAP-capable server with an empty list is the degenerate case
        // of the same stall
        $this->feed(':srv CAP * LS :');

        $this->assertSame(1, $this->countSent("CAP END\r\n"), 'CAP END must be sent for an empty capability list');
    }

    public function test_multiline_cap_ls_accumulates_and_acts_only_on_final_line(): void
    {
        // IRCv3.2: the trailing * marks a continuation; the list is
        // complete only on the line without it
        $this->feed(':srv CAP * LS * :multi-prefix account-notify');
        $this->assertSame(0, $this->countSent("CAP REQ :multi-prefix\r\n"), 'no REQ before the list is final');
        $this->assertSame(0, $this->countSent("CAP END\r\n"), 'no END before the list is final');

        $this->feed(':srv CAP * LS * :chghost');
        $this->assertSame(0, $this->countSent("CAP REQ :multi-prefix\r\n"), 'still no REQ on a continuation line');
        $this->assertSame(0, $this->countSent("CAP END\r\n"), 'still no END on a continuation line');

        // final line carries the last segment: caps from ALL segments count
        $this->feed(':srv CAP * LS :extended-join sasl');

        $this->assertSame(1, $this->countSent("CAP REQ :multi-prefix\r\n"), 'multi-prefix from the FIRST segment must be requested');
        $this->assertSame(1, $this->countSent("CAP REQ :extended-join\r\n"), 'extended-join from the FINAL segment must be requested');
        // sasl advertised but not configured — no REQ, no deferral
        $this->assertSame(0, $this->countSent("CAP REQ :sasl\r\n"), 'sasl must not be requested when not configured');
        $this->assertSame(1, $this->countSent("CAP END\r\n"), 'CAP END must be sent exactly once after the final line');
    }

    public function test_unterminated_multiline_sends_nothing(): void
    {
        // a truncated negotiation must not fire partial REQs or END
        $this->feed(':srv CAP * LS * :multi-prefix account-tag');

        $this->assertSame(0, $this->countSent("CAP REQ :multi-prefix\r\n"), 'no REQ without the terminating line');
        $this->assertSame(0, $this->countSent("CAP END\r\n"), 'no END without the terminating line');
    }

    public function test_single_line_negotiation_unchanged(): void
    {
        // regression pin: non-302 servers send one plain line
        $this->feed(':srv CAP * LS :multi-prefix');

        $this->assertSame(1, $this->countSent("CAP REQ :multi-prefix\r\n"), 'multi-prefix REQ missing');
        $this->assertSame(1, $this->countSent("CAP END\r\n"), 'CAP END must be sent exactly once');
    }
}
