<?php

namespace App\Services\Weather;

/**
 * Our own vocabulary for what the sky is doing.
 *
 * Providers each have their own code list, and both clients have to draw an
 * icon and print a word for whatever comes back. Mapping to a small fixed set
 * here means a provider swap never reaches the clients, and there is no code a
 * client has not been taught to render.
 */
enum WeatherCondition: string
{
    case Clear = 'clear';
    case PartlyCloudy = 'partly_cloudy';
    case Cloudy = 'cloudy';
    case Rain = 'rain';
    case Storm = 'storm';
    case Snow = 'snow';
    case Fog = 'fog';

    /** OpenWeatherMap groups its codes by the leading digit. */
    public static function fromOpenWeather(int $code): self
    {
        return match (true) {
            $code >= 200 && $code < 300 => self::Storm,
            $code >= 300 && $code < 600 => self::Rain,
            $code >= 600 && $code < 700 => self::Snow,
            $code >= 700 && $code < 800 => self::Fog,
            $code === 800 => self::Clear,
            $code === 801 || $code === 802 => self::PartlyCloudy,
            default => self::Cloudy,
        };
    }
}
