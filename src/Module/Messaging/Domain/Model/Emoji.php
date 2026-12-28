<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Model;

/**
 * The emoji the application offers: to write, and the only ones a reaction may be. No names: a
 * screen reader says each in its reader's language.
 */
final class Emoji
{
    /** Offered next to a message, before the whole list. */
    public const array QUICK = ['👍', '❤️', '😂', '🎉', '😮', '😢'];

    /** By group (messaging.emoji.<group> in the translations). */
    private const array GROUPS = [
        'faces' => '😀 😃 😄 😁 😆 😅 😂 🤣 🙂 😉 😊 😇 😍 🥰 😘 😋 😜 🤪 🤗 🤭 🤔 🤨 😐 😏 🙄 😬 😌 😴 😷 🤒 🥳 😎 🤓 😕 😟 🙁 😮 😲 🥺 😢 😭 😱 😓 😩 😤 😡 🤯 😳',
        'gestures' => '👍 👎 👌 🤌 ✌️ 🤞 🤙 👈 👉 👆 👇 ☝️ 👋 ✋ 👏 🙌 🤝 🙏 💪 ✍️ 👀 🤷 🤦 🙋',
        'hearts' => '❤️ 🧡 💛 💚 💙 💜 🖤 🤍 💔 💯 ✨ ⭐ 🔥 💥 🎉 🎊',
        'work' => '✅ ❌ ❓ ❗ ⚠️ ⛔ 🚀 🎯 📌 📎 📅 ⏰ ⏳ 📈 📉 📊 📝 📁 📦 📞 📧 💡 🔔 🔒 🔑 🔍 🔧 💻 💰 🏆',
        'nature' => '🌞 🌧️ ❄️ 🌈 🌍 🌱 🌳 🌸 🍀 🐶 🐱 🐢 🐝 🦄 🐛',
        'food' => '☕ 🍵 🍺 🍷 🥂 🍕 🍝 🍔 🥗 🍎 🍌 🍰 🍪 🍦 🎂',
        'things' => '⚽ 🏀 🎮 🎵 🎁 🏠 🏢 🏖️ 🚗 🚲 🚆 ✈️',
    ];

    /**
     * @return array<string, list<string>>
     */
    public static function groups(): array
    {
        return array_map(static fn (string $group): array => explode(' ', $group), self::GROUPS);
    }

    public static function isOffered(string $emoji): bool
    {
        return array_any(self::groups(), static fn (array $group): bool => \in_array($emoji, $group, true));
    }
}
