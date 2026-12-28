<?php

namespace Irc;
require_once 'Consts.php';

use Revolt\EventLoop;
use Amp\Socket\Socket;
use Amp\Socket\ConnectContext;
use Amp\Socket\ClientTlsContext;
use Monolog\Logger;
use function Amp\Socket\connect;

function stripForTerminal(string $str): string {
    $str = preg_replace("/(\x1b\[|\x9b)[^@-_]*[@-_]|\x1b[@-_]/", "", $str) ?? '';
    $str = preg_replace("/[\x1-\x1f]/", "", $str) ?? '';
    return $str;
}

/**
 * @package Irc
 */
class Client extends EventEmitter
{
    const DEFAULT_PORT = '6667';

    public bool $exit = false;
    /**
     * Per-network user system bundle (library\user\UserSystem) set by
     * UserSystemFactory at spawn time; the PM commands and the acl user
     * resolver read it to reach the RIGHT network's identity service.
     * Typed loosely (null when no user system is wired) so the Irc
     * namespace stays independent of library\user.
     */
    public ?object $userSystem = null;
    protected string $name = 'phpump';
    protected string $realName = 'we pumpin!';
    protected ?string $serverPassword = null;
    /**
     * OPTIONNAME => Value
     * Name always uppercased
     * @var array<string, mixed>
     */
    protected array $options = array();
    protected bool $reconnect = true;
    protected int $reconnectInterval = 3000;
    protected bool $rawMode = false;
    /**
     * ChannelName => ChannelName
     * @var array<string, string>
     */
    protected array $onChannels = [];

    protected ?ConnectContext $connectContext;
    protected ?Socket $socket = null;
    public bool $isConnected = false;

    protected string $inQ = '';

    protected ?int $lastRecvTime = null;
    protected ?int $awaitingPong = null;
    protected ?string $timeoutWatcherID = null;
    /**
     * If we have connected and received the welcome thus ready to do any command
     */
    protected bool $ircEstablished = false;

    protected string $saslUser = "";
    protected string $saslPass = "";

    private ?string $nickHost = null;

    private int $ErrDelay = 0;

    /**
     * IRCv3 Capability enabled
     * @var list<string>
     */
    protected array $caps = [];
    /**
     * IRCv3.2 multiline CAP LS accumulator: caps from `LS *` continuation
     * lines collect here until the final line arrives (#134).
     * @var list<string>
     */
    protected array $capLsBuffer = [];

    public function getNickHost(): ?string {
        return $this->nickHost;
    }

    public function __construct(
        protected string $nick,
        protected string $server,
        public Logger $log,
        protected string $port = self::DEFAULT_PORT,
        protected string $bindIP = '0',
        protected bool $ssl = false)
    {
        //attach basic triggers
        $this->on('message', array($this, 'handleMessage'));

        if ($bindIP != '0') {
            $this->connectContext = (new ConnectContext)->withBindTo($bindIP);
        } else {
            $this->connectContext = (new ConnectContext);
        }
        if ($ssl) {
            $this->connectContext = $this->connectContext->withTlsContext((new ClientTlsContext($server))->withoutPeerVerification());
        }
        $this->log->debug("Bot made", compact('nick'));
    }

    public function exit(): void
    {
        $this->exit = true;
    }

    /**
     * @return \Amp\Future<mixed>
     */
    public function go(): \Amp\Future
    {
        $this->log->debug("Bot go called");

        return \Amp\async(function(): void {
            while ($this->reconnect && !$this->exit) {
                $this->log->info("connecting to $this->server . ':' . $this->port\n");
                try {
                    $this->socket = connect($this->server . ':' . $this->port, $this->connectContext);
                    $this->log->info("connected. . .");
                    if ($this->ssl) {
                        $this->log->info("starting tls");
                        $this->socket->setupTls();
                        $this->log->info("tls setup");
                    }
                } catch (\Exception $e) {
                    $this->log->info("connect failed " . $e->getMessage() . " reconnecting in 120 seconds.");
                    \Amp\delay(120);
                    continue;
                }
                $this->isConnected = true;
                //Yay connected, try CAP and login
                $this->send('CAP LS');
                $this->sendLogin(); //TODO we might need to WAIT if we are doing sasl auth
                while ($this->isConnected) {
                    $this->doRead();
                }
                $delay = $this->ErrDelay+10;
                if($this->exit) {
                    $this->log->info("Skipping reconnect, bot asked to exit");
                }else {
                    $this->log->info("Reconnecting in $delay seconds...");
                    \Amp\delay($delay);
                }  
                $this->ErrDelay = 0;
            }
        });
    }

    protected function doRead(): void
    {
            if(!isset($this->socket))
                return;
            $s = $this->socket->read();
            if ($s === null) {
                $this->onDisconnect();
                return;
            }
            $this->lastRecvTime = time();
            if ($this->timeoutWatcherID != null) {
                EventLoop::cancel($this->timeoutWatcherID);
            }
            $this->timeoutWatcherID = EventLoop::delay(160, $this->pingCheck(...));
            $this->inQ .= $s;
            if ($this->hasLine()) {
                $this->doLine();
            }
    }

    protected function onDisconnect(): void
    {
        $this->log->info("disconnected");
        $this->sendQ = [];
        if ($this->sendWatcherID != null) {
            EventLoop::cancel($this->sendWatcherID);
            $this->sendWatcherID = null;
        }
        if ($this->timeoutWatcherID != null) {
            EventLoop::cancel($this->timeoutWatcherID);
        }
        if(isset($this->socket) && !$this->socket->isClosed())
            $this->socket->close();
        $this->ircEstablished = false;
        $this->isConnected = false;
        $this->awaitingPong = null;
        $this->onChannels = [];
        $this->inQ = '';
        $this->caps = [];
        // a truncated multiline CAP LS (continuations, no final line) must
        // not leak stale caps into the next connection's negotiation (#134)
        $this->capLsBuffer = [];
        //WHO replies can never arrive on a dead connection; resolve pending
        //whox futures with whatever entries they collected (possibly none)
        foreach (array_keys($this->whoxPending) as $token) {
            $this->resolveWhox((string)$token);
        }
        $this->emit('disconnected', new Event\DisconnectedEvent(
            time: time(), event: 'disconnected', sender: $this
        ));
    }

    //TODO use a lambda not a public function
    public function pingCheck(): void
    {
        $this->timeoutWatcherID = null;
        if ($this->awaitingPong != null) {
            $this->socket?->close();
            $this->log->info("Closed connection do to ping timeout.");
            return;
        }
        $this->awaitingPong = time();
        $this->send("PING :" . $this->awaitingPong);
        $this->timeoutWatcherID = EventLoop::delay(160, $this->pingCheck(...));
    }

    /**
     * @throws \Exception
     * @throws \Amp\ByteStream\ClosedException
     * @throws \Amp\ByteStream\StreamException
     */
    public function sendNow(string $line): void
    {
        if (!$this->isConnected)
            throw new \Exception("Not connected");
        $this->log->info("SENDNOW", ['data' => stripForTerminal($line)]);
        if(!isset($this->socket))
            throw new \Exception("sendNow called but socket is null");
        $this->socket->write($line);
    }

    public function hasLine(): bool
    {
        return (str_contains($this->inQ, "\r") || str_contains($this->inQ, "\n"));
    }

    public function getLine(): ?string
    {
        $r = strpos($this->inQ, "\r");
        $n = strpos($this->inQ, "\n");
        if ($r === false && $n === false) {
            return null;
        }
        $end = (int)max($r, $n) + 1;
        $line = substr($this->inQ, 0, $end);
        $this->inQ = substr($this->inQ, $end);
        return trim($line, "\r\n");
    }

    protected function sendLogin(): void
    {
        if ($this->rawMode)
            return;

        if ($this->serverPassword != '')
            $this->send(CMD_PASS, $this->serverPassword);

        if (empty($this->name))
            $this->name = $this->nick;

        if (empty($this->realName))
            $this->realName = $this->name;

        $this->nick();
        $this->send(CMD_USER, $this->name, $this->name, $this->name, $this->realName);
    }

    public function isEstablished(): bool
    {
        return $this->ircEstablished;
    }

    /**
     * @return list<string>
     */
    public function getCaps(): array {
        return $this->caps;
    }

    public function hasCap(string $cap): bool {
        return in_array(strtolower($cap), array_map(strtolower(...), $this->caps));
    }

    public function getNick(): string
    {
        return $this->nick;
    }

    public function getServerDesc(): string
    {
        return $this->server . ':' . $this->port . ($this->ssl ? ' ssl' : '');
    }

    public function isCurrentNick(string $nick): bool
    {
        return strtolower($nick) == strtolower($this->nick);
    }

    public function setNick(string $nick): static
    {
        if ($this->isConnected || $this->ircEstablished) {
            //Change nick via NICK command
            //The response of it will change it internally then
            //It's possible that the nick is taken, we try to stay in sync
            $this->nick($nick);
        } else {
            //Else we just change it internally directly
            $this->nick($nick);
            $this->nick = $nick;
        }

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        if (!$this->isConnected) {
            $this->name = $name;
        } else {
            //Set it on the next disconnect
            $this->once('disconnected', function (object $_e, Client $c) use ($name) {
                $c->setName($name);
            });
        }

        return $this;
    }

    public function getRealName(): string
    {
        return $this->realName;
    }

    public function setRealName(string $realName): static
    {
        if (!$this->isConnected) {
            $this->realName = $realName;
        } else {
            //Set it on the next disconnect
            $this->once('disconnected', function (object $_e, Client $c) use ($realName) {
                $c->setRealName($realName);
            });
        }

        return $this;
    }

    public function getServerPassword(): ?string
    {
        return $this->serverPassword;
    }

    public function setServerPassword(string $password): static
    {
        if (!$this->isConnected) {
            $this->serverPassword = $password;
        }

        return $this;
    }

    /**
     * Update the server this client connects/reconnects to. Takes effect on the
     * next reconnect (call reconnect() to force one). Rebuilds the connect
     * context the same way the constructor does.
     */
    public function setServer(string $server, string $port = self::DEFAULT_PORT, bool $ssl = false, ?string $password = null, ?bool $throttle = null, ?string $bindIP = null): static
    {
        $this->server = $server;
        $this->port = $port;
        $this->ssl = $ssl;
        if ($bindIP !== null) {
            $this->bindIP = $bindIP;
        }
        // Rebuild connect context exactly as the constructor does.
        if ($this->bindIP != '0') {
            $this->connectContext = (new ConnectContext)->withBindTo($this->bindIP);
        } else {
            $this->connectContext = (new ConnectContext);
        }
        if ($this->ssl) {
            $this->connectContext = $this->connectContext->withTlsContext((new ClientTlsContext($this->server))->withoutPeerVerification());
        }
        if ($password !== null) {
            $this->serverPassword = $password;
        }
        if ($throttle !== null) {
            $this->doThrottle = $throttle;
        }
        return $this;
    }

    /**
     * Force a reconnect: close the current socket so the go() reconnect loop
     * reconnects to $this->server (which setServer may have changed). Safe no-op
     * if there is no live socket.
     */
    public function reconnect(): void
    {
        if (isset($this->socket) && !$this->socket->isClosed()) {
            $this->socket->close();
        }
    }
/* currently not used but if we enabled them it would have two intervals, one for normal and one longer for error
    also a retry amount

    public function getReconnectInterval(): int
    {
        return $this->reconnectInterval;
    }

    public function setReconnectInterval($interval)
    {
        $this->reconnectInterval = $interval;
    }
*/
    public function enableReconnection(): static
    {
        $this->reconnect = true;
        return $this;
    }

    public function disableReconnection(): static
    {
        $this->reconnect = false;
        return $this;
    }

    public function enableRawMode(): static
    {
        $this->rawMode = true;
        return $this;
    }

    public function disableRawMode(): static
    {
        $this->rawMode = false;
        return $this;
    }

    public function getOption(string $option, mixed $defaultValue = null): mixed
    {
        return ($this->options[strtoupper($option)] ?? $defaultValue);
    }

    public function hasOption(string $option): bool
    {
        return array_key_exists(strtoupper($option), $this->options);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * some options are arrays
     * check if value is in options array
     * @param string $option
     * @param string $value
     * @return bool
     */
    public function inOptionValues(string $option, string $value): bool
    {
        $oValue = $this->getOption($option, array());
        if(!is_array($oValue))
            return false;
        return in_array($value, $oValue);
    }

    public function inOptionKeys(string $option, string $value): bool
    {
        $oValue = $this->getOption($option, array());
        if(!is_array($oValue))
            return false;
        return in_array($value, array_keys($oValue));
    }

    public function isChannel(string $nick): bool
    {
        return $this->inOptionValues('CHANTYPES', $nick[0]);
    }

    public function isUser(string $nick): bool
    {
        return !$this->isChannel($nick);
    }

    public function doLine(): static
    {
        while ($this->hasLine()) {
            $message = $this->getLine();

            if ($message === '') {
                $this->log->debug("doLine got empty message");
                return $this;
            }
            if ($message === null) {
                $this->log->debug("doLine got null type message");
                return $this;
            }

            $msg = Message::parse($message);
            if($msg === null) {
                $this->log->debug("Unable to parse message", compact('message'));
                continue;
            }
            if($msg->command == CMD_PING || $msg->command == CMD_PONG)
                $this->log->debug("IN", ['line' => stripForTerminal("$message")]);
            else
                $this->log->info("IN", ['line' => stripForTerminal("$message")]);
            $this->emit("message, message:{$msg->command}", new Event\MessageEvent(
                time: time(), event: "message", sender: $this,
                message: $msg, raw: $message
            ));
        }
        return $this;
    }

    public function setThrottle(bool $throttle): void
    {
        $this->doThrottle = $throttle;
    }

    public float $msg_since = 0;
    /**
     * @var array<string>
     */
    public array $sendQ = array();
    public bool $doThrottle = true;
    protected ?string $sendWatcherID = null;

    //Should only be called by watcher
    public function processSendq(): void
    {
        \Amp\async(function() {
            $this->log->debug("processing sendQ");
            if (empty($this->sendQ)) {
                $this->log->debug("sendQ empty");
                return;
            }
            if($this->socket == null) {
                $this->log->debug("sendQ socket null");
                return;
            }

            if ($this->doThrottle == false) {
                while (!empty($this->sendQ)) {
                    $msg = array_shift($this->sendQ);
                    if (preg_match("/(PING|PONG) .*/i", $msg))
                        $this->log->debug("OUT", ['line' => stripForTerminal($msg)]);
                    else
                        $this->log->info("OUT", ['line' => stripForTerminal($msg)]);
                    try {
                        $this->socket->write($msg);
                    } catch (\Exception $e) {
                        $this->log->info("Exception while writing", compact('e'));
                        $this->onDisconnect();
                        return;
                    }
                }
                $this->sendWatcherID = null;
                return;
            }

            $time = microtime(true);
            if ($time > $this->msg_since) {
                $this->msg_since = $time;
            }

            foreach ($this->sendQ as $key => $msg) {
                if ($this->msg_since - microtime(true) >= 10) {
                    break;
                }
                if (preg_match("/(PING|PONG) .*/i", $msg))
                    $this->log->debug("OUT", ['line' => stripForTerminal($msg)]);
                else
                    $this->log->info("OUT", ['line' => stripForTerminal($msg)]);
                try {
                    $this->socket->write($msg);
                } catch (\Exception $e) {
                    $this->log->info("Exception while writing", compact('e'));
                    $this->onDisconnect();
                    return;
                }
                $this->msg_since += 2 + ((strlen($msg) + 2) / 120);
                unset($this->sendQ[$key]);
            }
            $this->sendWatcherID = null;

            if (!empty($this->sendQ)) {
                $next = $this->msg_since - 10 - microtime(true) + 0.1;
                $this->log->debug("delay processing sendq for " . $next . "s");
                $this->sendWatcherID = EventLoop::delay($next, $this->processSendq(...));
            }
        });
    }

    /**
     * @param string|Message $command
     * @param string ...$args
     * @return $this
     */
    public function send(string|Message $command, string ...$args): static
    {
        $args = array_values(array_filter($args, function ($arg) {
            return $arg != '';
        }));

        $message = $command instanceof Message ? $command : new Message($command, $args);

        if (!$this->isConnected) {
            //We can't send anything, when we're not connected.
            //Should we really throw an error or let the user handle it via events?
            return $this;
        }
        //TODO if its a privmsg or notice perhaps line wrap it?
        if ($message->command == 'PRIVMSG' && isset($this->nickHost)) {
            $this->sendQ[] = mb_strcut((string)$message, 0, (508 - strlen(":{$this->nickHost} "))) . "\r\n";
        } else {
            $this->sendQ[] = mb_strcut((string)$message, 0, 510) . "\r\n";
        }

        if ($this->sendWatcherID == null) {
            $this->sendWatcherID = EventLoop::defer($this->processSendq(...));
        }

        $this->emit("sent, sent:$message->command", new Event\SentEvent(
            time: time(), event: "sent", sender: $this,
            message: $message
        ));
        return $this;
    }

    /**
     * $channel can be ['#chan','#chan2'] '#channel' or ['#chan'=>'pass', '#chan2'=>'']
     * @param string|array<string> $channel
     * @param string|null $password only used if channel is a string
     * @return $this
     */
    public function join(string|array $channel, ?string $password = null): static
    {
        $passString = '';

        if (is_array($channel)) {
            if (!array_is_list($channel)) {
                //channel => password array
                $channelString = implode(',', array_keys($channel));
                $passString = implode(',', array_values($channel));
            } else {
                $channelString = implode(',', $channel);
            }
        } else {
            $channelString = $channel;
            if ($password !== null)
                $passString = $password;
        }

        $this->send(CMD_JOIN, $channelString, $passString);

        return $this;
    }

    /**
     * @param string|array<string> $channel
     * @return $this
     */
    public function part(string|array $channel): static
    {
        $channel = is_array($channel) ? implode(',', $channel) : $channel;
        $this->send(CMD_PART, $channel);
        return $this;
    }

    /**
     * @param string|array<string>|null $channel
     * @param string|null $server
     * @return $this
     */
    public function names(string|array|null $channel = null, ?string $server = null): static
    {
        $channel = is_array($channel) ? implode(',', $channel) : $channel;
        $this->send(CMD_NAMES, $channel ?? '', $server ?? '');
        return $this;
    }

    public function onChannel(string $channel): bool {
        return in_array(strtolower($channel), array_map('strtolower', array_keys($this->onChannels)), true);
    }

    /**
     * @return string[]
     */
    public function getJoinedChannels(): array
    {
        return $this->onChannels;
    }

    /**
     * @param string|array<string>|null $channel
     * @param string|null $server
     * @return $this
     */
    public function listChannels(string|array|null $channel = null, ?string $server = null): static
    {
        $channel = is_array($channel) ? implode(',', $channel) : $channel;
        $this->send(CMD_LIST, $channel ?? '', $server ?? '');
        return $this;
    }

    public function pm(string $nick, string $message): static
    {
        $message = str_replace(["\r", "\n"], '', $message);
        $this->send(CMD_PRIVMSG, $nick, $message);
        return $this;
    }

    /**
     * WHOX query (IRCv3 WHO with %fields,token). Returns a Future that
     * resolves with a list of entries keyed by the requested field letters
     * ('u' user, 'h' host, 'n' nick, 'a' account with the logged-out
     * sentinels `0` and `*` mapped to null, 'f' flags, plus pass-through
     * for the other WHOX letters). It resolves on RPL_ENDOFWHO (315) for
     * the target, on timeout with whatever entries arrived so far, or on
     * disconnect.
     *
     * Wire details per the IRCv3 WHOX spec: 354 replies carry the field
     * values in the CANONICAL order `t,c,u,i,h,s,n,f,d,l,a,o,r` filtered
     * to the requested letters — NOT in request order — so replies are
     * mapped positionally against the canonical order. The `t` (token)
     * field is always added to the outgoing query as the correlation key
     * for 354 replies; it is stripped from the returned entries unless
     * the caller explicitly requested it. The token is a 1-3 digit
     * numeric string unique among pending queries and never `777`
     * (Nicks.php's legacy WHOX label).
     *
     * @param string $target channel or mask to query
     * @param string $fields non-empty field letters from tcuihsnfdlaor (duplicates collapse)
     * @return \Amp\Future<list<array<string, mixed>>>
     * @throws \InvalidArgumentException on an empty/multi-word target or invalid fields
     */
    public function whox(string $target, string $fields = 'uhnaf'): \Amp\Future
    {
        if ($target === '' || str_contains($target, ' '))
            throw new \InvalidArgumentException("whox target must be a single non-empty mask");
        $canonical = str_split('tcuihsnfdlaor');
        $letters = str_split($fields);
        if ($fields === '' || array_diff($letters, $canonical) !== [])
            throw new \InvalidArgumentException("whox fields must be non-empty letters from the WHOX set tcuihsnfdlaor");
        $requestedSet = array_flip($letters); //dedupes repeated letters
        $wantsToken = isset($requestedSet['t']);
        //the token field always rides the wire as the 354 correlation key
        $requestedSet['t'] = true;
        //outgoing letters in canonical reply order so 354 values map positionally
        $outgoing = implode('', array_filter($canonical, fn(string $l): bool => isset($requestedSet[$l])));

        if (count($this->whoxPending) >= 998)
            throw new \RuntimeException("whox token space exhausted by pending queries");
        do {
            //spec: token is digits only, at most 3 chars; never Nicks.php's 777
            $token = strval(random_int(1, 999));
        } while ($token === '777' || isset($this->whoxPending[$token]));

        /** @var \Amp\DeferredFuture<list<array<string, mixed>>> $deferred */
        $deferred = new \Amp\DeferredFuture();
        $this->whoxPending[$token] = [
            'deferred' => $deferred,
            'target' => $target,
            'fields' => $outgoing,
            'wantsToken' => $wantsToken,
            'entries' => [],
            'timer' => null,
        ];
        $this->whoxPending[$token]['timer'] = EventLoop::delay($this->whoxTimeout, function () use ($token): void {
            //resolve with whatever entries arrived before the timeout
            $this->resolveWhox($token);
        });

        $this->send('WHO', $target, "%$outgoing,$token");
        return $deferred->getFuture();
    }

    /**
     * Resolve a pending WHOX query by token: cancel its timeout watcher and
     * complete the future with the entries collected so far. Safe to call
     * for unknown or already-resolved tokens.
     */
    protected function resolveWhox(string $token): void
    {
        if (!isset($this->whoxPending[$token]))
            return;
        $pending = $this->whoxPending[$token];
        unset($this->whoxPending[$token]);
        if ($pending['timer'] !== null)
            EventLoop::cancel($pending['timer']);
        $pending['deferred']->complete($pending['entries']);
    }

    public function msg(string $target, string $message): static
    {
        $message = str_replace(["\r", "\n"], '', $message);
        return $this->pm($target, $message);
    }

    public function notice(string $nick, string $message): static
    {
        $message = str_replace(["\r", "\n"], '', $message);
        $this->send(CMD_NOTICE, $nick, $message);
        return $this;
    }

    public function nick(?string $nick = null): void
    {
        if ($nick === null)
            $nick = $this->nick;

        $this->send(CMD_NICK, $nick);
    }

    public function setSasl(string $user, string $pass): void {
        $this->saslUser = $user;
        $this->saslPass = $pass;
    }


    /**
     * @var Event\NamesReply|null
     */
    protected ?Event\NamesReply $namesReply = null;
    /**
     * @var ?array<string, Event\ListEntry>
     */
    protected ?array $listReply = null;

    protected bool $waitOnSasl = false;

    /**
     * Pending WHOX queries keyed by their wire token (PHP normalizes the
     * digit-string tokens to int array keys):
     * deferred => future to resolve, target => queried target,
     * fields => outgoing field letters in canonical reply order (always
     * including the internal 't' token), wantsToken => caller explicitly
     * asked for 't' in the entries, entries => replies collected so far,
     * timer => timeout watcher id
     * @var array<int|string, array{deferred: \Amp\DeferredFuture<list<array<string, mixed>>>, target: string, fields: string, wantsToken: bool, entries: list<array<string, mixed>>, timer: string|null}>
     */
    protected array $whoxPending = [];
    /**
     * Seconds before a WHOX future resolves with partial entries; 0 = immediate
     */
    protected int $whoxTimeout = 15;

    protected function handleMessage(Event\MessageEvent $e): void
    {
        /* This one handles basic server responses so that the user
           can care about useful functionality instead.

           You can use rawMode to disable automatic interaction in here.
        */

        if ($this->rawMode)
            return;

        $message = $e->message;

        switch ($message->command) {
            case "ERROR":
                $this->ErrDelay = 240;
                break;
            case CMD_PING:
                //Reply to pings
                $this->send(CMD_PONG, $message->getArg(0, $this->server));
                break;
            case CMD_PONG:
                if ($this->awaitingPong != null) {
                    $this->awaitingPong = null;
                }
                $this->emit("pong", new Event\PongEvent(
                    time: time(), event: "pong", sender: $this,
                    arg: $message->getArg(1)
                ));
                break;
            case "CAP":
                if($message->getArg(1) == "LS") {
                    // IRCv3.2 multiline lists: a trailing * marks a
                    // continuation, the list is final only on the line
                    // without it — accumulate segments and act once (#134)
                    if($message->getArg(2) === "*") {
                        $this->capLsBuffer = array_merge(
                            $this->capLsBuffer,
                            array_filter(explode(" ", (string) $message->getArg(3)), static fn (string $c): bool => $c !== '')
                        );
                        break;
                    }
                    $capsArg = $message->getArg(2);
                    if($capsArg === null) {
                        $this->log->warning("CAP LS reply missing capabilities argument", ['raw' => $e->raw]);
                        // treat as an empty final list — END must still go
                        // out or registration stalls (#134)
                    }
                    $caps = array_unique(array_merge(
                        $this->capLsBuffer,
                        explode(" ", (string) $capsArg)
                    ));
                    $this->capLsBuffer = [];
                    $this->waitOnSasl = false;
                    if(in_array('multi-prefix', $caps)) {
                        $this->send("CAP REQ :multi-prefix");
                    }
                    if(in_array('account-tag', $caps)) {
                        $this->send("CAP REQ :account-tag");
                    }
                    if(in_array('extended-join', $caps)) {
                        $this->send("CAP REQ :extended-join");
                    }
                    if($this->saslPass != "" && in_array('sasl', $caps)) {
                        $this->send("CAP REQ :sasl");
                        $this->waitOnSasl = true;
                    }
                    // CAP END is mandatory once the list is final, even
                    // with zero REQs: ircds hold registration open until
                    // they see it, so a server offering none of our caps
                    // must not leave the negotiation dangling (#134).
                    // SASL is the one exception — its END is deferred to
                    // the CAP ACK path below.
                    if(!$this->waitOnSasl) {
                        $this->send("CAP END");
                    }
                }
                if($message->getArg(1) == "ACK") {
                    $capsArg = $message->getArg(2);
                    if($capsArg === null) {
                        $this->log->warning("CAP ACK reply missing capabilities argument", ['raw' => $e->raw]);
                        break;
                    }
                    $this->caps = explode(" ", $capsArg);
                    if(in_array('sasl', $this->caps)) {
                        $this->send("AUTHENTICATE PLAIN");
                        //$this->send("AUTHENTICATE +");
                        $this->send("AUTHENTICATE " . base64_encode("{$this->saslUser}\x00{$this->saslUser}\x00{$this->saslPass}"));
                        if($this->waitOnSasl) {
                            $this->send("CAP END");
                            $this->waitOnSasl = false;
                        }
                    }
                }
                break;
            case CMD_JOIN:
                //Emit channel join events
                $nick = $message->nick ?: $this->nick;
                $channel = $message->getArg(0);
                if($channel === null) {
                    $this->log->warning("Malformed JOIN event: missing channel argument", ['raw' => $e->raw]);
                    throw new \RuntimeException("Malformed JOIN event: missing channel argument");
                }
                if($nick == $this->getNick()) {
                    $this->onChannels[$channel] = $channel;
                }

                //extended-join adds two params: JOIN #chan account :realname
                //(`*` account = unauthenticated); they take precedence over
                //the account tag, which is the fallback on the old 1-param form
                $tagAccount = ($message->tags['account'] ?? null) === '*' ? null : ($message->tags['account'] ?? null);
                $account = $tagAccount;
                $realname = null;
                if($message->getArg(2) !== null) {
                    $account = $message->getArg(1) === '*' ? null : $message->getArg(1);
                    $realname = $message->getArg(2);
                }

                $this->emit("join, join:$channel, join:$nick, join:$channel:$nick", new Event\JoinEvent(
                    time: time(), event: "join", sender: $this,
                    nick: $nick, ident: $message->name ?? '', host: $message->host ?? '',
                    identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                    chan: $channel, account: $account, realname: $realname
                ));
                break;
            case CMD_PART:
                //Emit channel part events
                $nick = $message->nick ?: $this->nick;
                $channel = $message->getArg(0);
                if($channel === null) {
                    $this->log->warning("Malformed PART event: missing channel argument", ['raw' => $e->raw]);
                    throw new \RuntimeException("Malformed PART event: missing channel argument");
                }
                if($nick == $this->getNick()) {
                    unset($this->onChannels[$channel]);
                }

                $account = ($message->tags['account'] ?? null) === '*' ? null : ($message->tags['account'] ?? null);
                $this->emit("part, part:$channel, part:$nick, part:$channel:$nick", new Event\PartEvent(
                    time: time(), event: "part", sender: $this,
                    nick: $nick, ident: $message->name ?? '', host: $message->host ?? '',
                    identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                    chan: $channel, account: $account
                ));
                break;
            case CMD_KICK:
                //Emit kick events
                $channel = $message->getArg(0);
                $nick = $message->getArg(1);
                if($channel === null || $nick === null) {
                    $this->log->warning("Malformed KICK event: missing channel or target", [
                        'raw' => $e->raw, 'chan' => $channel, 'target' => $nick,
                    ]);
                    throw new \RuntimeException("Malformed KICK event: missing channel or target");
                }
                if($nick == $this->getNick()) {
                    unset($this->onChannels[$channel]);
                }

                $kickNick = $nick;
                $account = ($message->tags['account'] ?? null) === '*' ? null : ($message->tags['account'] ?? null);
                $this->emit("kick, kick:$channel, kick:$kickNick, kick:$channel:$kickNick", new Event\KickEvent(
                    time: time(), event: "kick", sender: $this,
                    nick: $message->nick ?? '', ident: $message->name ?? '', host: $message->host ?? '',
                    identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                    chan: $channel, target: $kickNick, account: $account
                ));
                break;
            case CMD_NOTICE:
                //Emit notice message events
                $from = $message->nick;
                $to = $message->getArg(0);
                if($to === null) {
                    $this->log->warning("Malformed NOTICE event: missing target", ['raw' => $e->raw]);
                    throw new \RuntimeException("Malformed NOTICE event: missing target");
                }
                $text = $message->getArg(1, '');

                $account = ($message->tags['account'] ?? null) === '*' ? null : ($message->tags['account'] ?? null);
                $this->emit("notice, notice:$to, notice:$to:$from", new Event\NoticeEvent(
                    time: time(), event: "notice", sender: $this,
                    nick: $message->nick ?? '', ident: $message->name ?? '', host: $message->host ?? '',
                    identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                    to: $to, text: $text, account: $account
                ));
                break;
            case CMD_MODE:
                $this->emit("mode", new Event\ModeEvent(
                    time: time(), event: "mode", sender: $this,
                    nick: $message->nick ?? '', ident: $message->name ?? '', host: $message->host ?? '',
                    identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                    target: $message->getArg(0) ?? '', args: array_splice($message->args, 1)
                ));
                break;
            case RPL_CHANNELMODEIS:
                $this->emit(RPL_CHANNELMODEIS, new Event\ChannelModeIsEvent(
                    time: time(), event: RPL_CHANNELMODEIS, sender: $this,
                    nick: $message->nick ?? '', ident: $message->name ?? '', host: $message->host ?? '',
                    identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                    chan: $message->getArg(1) ?? '', args: array_splice($message->args, 2)
                ));
                break;
            case CMD_PRIVMSG:
                //Handle private messages (Normal chat messages)
                $from = $message->nick;
                $to = $message->getArg(0);
                if($to === null)
                    break;
                $text = $message->getArg(1, '');
                $account = ($message->tags['account'] ?? null) === '*' ? null : ($message->tags['account'] ?? null);

                if ($this->isChannel($to)) {
                    $this->emit("chat, chat:$to, chat:$to:$from", new Event\ChatEvent(
                        time: time(), event: "chat", sender: $this,
                        nick: $message->nick ?? '', ident: $message->name ?? '', host: $message->host ?? '',
                        identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                        chan: $to, text: $text, account: $account
                    ));
                    break;
                }

                $this->emit("pm, pm:$to, pm:$to:$from", new Event\PmEvent(
                    time: time(), event: "pm", sender: $this,
                    nick: $message->nick ?? '', ident: $message->name ?? '', host: $message->host ?? '',
                    identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                    to: $to, text: $text, account: $account
                ));
                break;
            case RPL_NAMREPLY:
                if($this->namesReply != null) {
                    $this->namesReply->names = array_merge($this->namesReply->names, explode(' ', $message->getArg(3, '')));
                } else {
                    $this->namesReply = new Event\NamesReply();
                    $this->namesReply->nick = $message->getArg(0, '');
                    $this->namesReply->channelType = $message->getArg(1, '');
                    $this->namesReply->chan = $message->getArg(2, '');
                    $this->namesReply->names = explode(' ', $message->getArg(3, ''));
                }
                break;
            case RPL_ENDOFNAMES:
                if (empty($this->namesReply))
                    break;

                $channel = $this->namesReply->chan;

                $this->emit("names, names:$channel", new Event\NamesEvent(
                    time: time(), event: "names", sender: $this,
                    chan: $channel, names: $this->namesReply
                ));
                $this->namesReply = null;
                break;
            case RPL_LISTSTART:
                $this->listReply = array();
                break;
            case RPL_LIST:
                $channel = $message->getArg(1);
                if($channel === null)
                    break;
                $this->listReply[$channel] = new Event\ListEntry(
                    chan: $channel,
                    userCount: $message->getArg(2, ''),
                    topic: $message->getArg(3, '')
                );
                break;
            case RPL_LISTEND:
                $this->emit('list', new Event\ListEvent(
                    time: time(), event: 'list', sender: $this,
                    items: $this->listReply ?? []
                ));
                $this->listReply = null;
                break;
            case RPL_WELCOME:
                //correct internal nickname, if given a new one by the server
                $this->nick = $message->getArg(0, $this->nick);
                $this->ircEstablished = true;
                $this->emit('welcome', new Event\WelcomeEvent(
                    time: time(), event: 'welcome', sender: $this
                ));
                //$this->send("USERHOST {$this->nick}");
                $this->send(CMD_WHOIS, $this->nick);
                break;
            case RPL_WHOISUSER:
                //var_dump($message);
                if ($message->getArg(1) === $this->nick) {
                    $ident = $message->getArg(2);
                    $host = $message->getArg(3);
                    $this->nickHost = "{$this->nick}!{$ident}@$host";
                }
                break;
            /* this didnt give what i wanted due to servers hiding hostmasks
            case RPL_USERHOST:
                //only worried about ourself ATM
                $rpl = $message->getArg(1);
                if(!preg_match("/([^ =*]+)*?=[+-]([^ ]+)/", $rpl, $m)) {
                    break;
                }
                if(strtolower($m[1]) == strtolower($this->nick)) {
                    $this->nickHost = "{$this->nick}!{$m[2]}";
                }
                break;
            */
            case RPL_ISUPPORT:
                $args = $message->args;
                unset($args[0], $args[count($args)]);

                foreach ($args as $arg) {
                    @list($key, $val) = explode('=', $arg, 2);
                    // @phpstan-ignore nullCoalesce.variable
                    $val = $val ?? '';

                    //handle some keys specifically
                    switch (strtolower($key)) {
                        case 'prefix':
                            list($modes, $prefixes) = explode(')', ltrim($val, '('));
                            $modes = str_split($modes);
                            $prefixes = str_split($prefixes);
                            $val = array();
                            foreach ($modes as $k => $v)
                                $val[$prefixes[$k]] = $v;
                            break;
                        case 'chantypes':
                        case 'statusmsg':
                        case 'elist':
                            $val = str_split($val);
                            break;
                        case 'chanmodes':
                        case 'language':
                            $val = explode(',', $val);
                            break;
                    }
                    $this->options[strtoupper($key)] = $val;
                }

                $this->emit('options', new Event\OptionsEvent(
                    time: time(), event: 'options', sender: $this,
                    options: $this->options
                ));
                break;
            case ERR_NICKNAMEINUSE:
                if(!$this->isEstablished())
                    $this->setNick(str_shuffle($this->nick));
                break;
                //sometimes connecting to znc or a server will change our nick like so
                //:knivey!~knivy@2001:bc8:182c:a4e::1 NICK :sludg
            case CMD_NICK:
                $newNick = $message->getArg(0);
                $sourceNick = $message->nick;
                if($newNick === null || $sourceNick === null) {
                    $this->log->warning("Malformed NICK event: missing source or new nick", [
                        'raw' => $e->raw, 'source' => $sourceNick, 'new' => $newNick,
                    ]);
                    throw new \RuntimeException("Malformed NICK event: missing source or new nick");
                }
                if($this->getNick() == $sourceNick) {
                    $this->nick = $newNick;
                }
                $account = ($message->tags['account'] ?? null) === '*' ? null : ($message->tags['account'] ?? null);
                $this->emit("nick", new Event\NickEvent(
                    time: time(), event: "nick", sender: $this,
                    nick: $sourceNick, ident: $message->name ?? '', host: $message->host ?? '',
                    identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                    old: $sourceNick, new: $newNick, account: $account
                ));
                break;
            case "QUIT":
                $account = ($message->tags['account'] ?? null) === '*' ? null : ($message->tags['account'] ?? null);
                $this->emit("quit", new Event\QuitEvent(
                    time: time(), event: "quit", sender: $this,
                    nick: $message->nick ?? '', ident: $message->name ?? '', host: $message->host ?? '',
                    identhost: $message->getIdentHost(), fullhost: $message->getHostString(),
                    text: $message->getArg(0) ?? '', account: $account
                ));
                break;
            case RPL_WHOSPCRPL:
                //WHOX query reply: args are [client, <one value per requested
                //field in CANONICAL order t,c,u,i,h,s,n,f,d,l,a,o,r filtered
                //to the requested set>] — never in request order, and the
                //first value is always our 't' token since we always send it
                $token = $message->getArg(1);
                if ($token === null || !isset($this->whoxPending[$token])) {
                    //other clients on the network can issue their own WHOX
                    //queries (e.g. Nicks.php's legacy `%tnchuf,777` backfill);
                    //354s carrying tokens we did not generate are re-emitted
                    //as plain numerics so legacy subscribers still see them
                    $this->emit($message->command, new Event\NumericEvent(
                        time: time(), event: $message->command, sender: $this,
                        message: $message
                    ));
                    break;
                }
                $whoxPending = $this->whoxPending[$token];
                $entry = [];
                foreach (str_split($whoxPending['fields']) as $i => $letter) {
                    $value = $message->getArg(1 + $i);
                    if ($value === null) {
                        //server sent fewer fields than requested
                        continue;
                    }
                    if ($letter === 't' && !$whoxPending['wantsToken'])
                        continue; //internal correlation token, not a caller field
                    if ($letter === 'a' && ($value === '0' || $value === '*')) {
                        //WHOX signals "not logged into an account" with 0
                        //(spec; some servers send *); both map to null
                        $value = null;
                    }
                    $entry[$letter] = $value;
                }
                $this->whoxPending[$token]['entries'][] = $entry;
                break;
            case RPL_ENDOFWHO:
                //finish any WHOX futures waiting on this target, then keep
                //the old default-case behavior of emitting the numeric event
                $endTarget = $message->getArg(1);
                if ($endTarget !== null) {
                    foreach ($this->whoxPending as $token => $whoxPending) {
                        if (strtolower($whoxPending['target']) === strtolower($endTarget))
                            $this->resolveWhox((string)$token);
                    }
                }
                $this->emit($message->command, new Event\NumericEvent(
                    time: time(), event: $message->command, sender: $this,
                    message: $message
                ));
                break;
            default:
                $this->emit($message->command, new Event\NumericEvent(
                    time: time(), event: $message->command, sender: $this,
                    message: $message
                ));
        }
    }

}