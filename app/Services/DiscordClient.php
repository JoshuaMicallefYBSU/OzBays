<?php

namespace App\Services;

use GuzzleHttp\Client;
use Carbon\Carbon;

class DiscordClient
{
    private $client;

    public function __construct()
    {
        $this->client = new Client([
            'base_uri' => 'https://discord.com/api/v10/',
            // Never hold up a page or job for long when Discord is down
            'connect_timeout' => 3,
            'timeout' => 5,
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bot '.config('services.discord.bot_token'),
            ],
        ]);
    }

    // Get Discord Client (For external use outside of this php file)
    public function getClient() {
        return $this->client;
    }

    public function sendMessage($channelId, $message)
    {
        $response = $this->client->post("channels/{$channelId}/messages", [
            'json' => [
                "content" => $message
            ]
        ]);

        return $response->getStatusCode() == 200;
    }

    public function sendMessageWithEmbed($channelId, $title, $description, $color)
    {
        $response = $this->client->post("channels/{$channelId}/messages", [
            'json' => [
                "tts" => false,
                "embeds" => [
                    [
                        'title' => $title,
                        'description' => $description,
                        'color' => hexdec($color),
                        'footer' => ['text' => Carbon::now('UTC')->format('H:i') . "z | OzBays Slot Management"],
                    ]
                ]
            ]
        ]);

        return $response;
    }

    public function editMessageWithEmbed($channelId, $messageId, $title, $description)
    {
        $response = $this->client->patch("channels/{$channelId}/messages/{$messageId}", [
            'json' => [
                "tts" => false,
                "embeds" => [
                    [
                        'title' => $title,
                        'description' => $description,
                        'color' => hexdec('0080C9'),
                        'footer' => ['text' => Carbon::now('UTC')->format('H:i') . "z | OzBays Slot Management"],
                    ]
                ]
            ]
        ]);

        return $response;
    }

    }

