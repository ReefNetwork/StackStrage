<?php

namespace ree_jp\stackstorage\api;

use pocketmine\item\Item;
use pocketmine\nbt\LittleEndianNbtSerializer;
use pocketmine\nbt\tag\ByteArrayTag;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\IntArrayTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\tag\Tag;
use ree_jp\stackstorage\StackStoragePlugin;
use UnhandledMatchError;

class ItemService
{
    static function itemToJson(Item $item): string
    {
        $raw = $item->getNamedTag()->getString("ss_raw_json", "");
        if ($raw !== "") {
            return $raw;
        }
        try {
            $cloneItem = (clone $item)->setCount(1);
            $itemNbt = $cloneItem->nbtSerialize();
            return json_encode(self::nbtToJson($itemNbt));
        } catch (\Throwable $e) {
            self::logDecodeError("itemToJson:" . get_class($item) . ":" . $item->getTypeId() . ":" . $item->getName() . ":" . json_encode($item->getNamedTag()), "tojson:" . get_class($e) . ": " . $e->getMessage());
            return json_encode(["id" => 0, "count" => 0]);
        }
    }

    static function customItemFromLegacyId(int $id, string $json): ?Item
    {
        try {
            if (!class_exists("alvin0319\\CustomItemLoader\\CustomItemManager")) {
                return null;
            }
            static $byId = null;
            if ($byId === null) {
                $byId = [];
                $cfg = \pocketmine\Server::getInstance()->getDataPath() . "plugin_data/CustomItemLoader/config.yml";
                if (is_file($cfg)) {
                    $parsed = @yaml_parse_file($cfg);
                    if (is_array($parsed) && isset($parsed["items"]) && is_array($parsed["items"])) {
                        foreach ($parsed["items"] as $name => $data) {
                            if (is_array($data) && isset($data["id"]) && is_numeric($data["id"])) {
                                $byId[(int) $data["id"]] = [$name, $data];
                            }
                        }
                    }
                }
            }
            if (!isset($byId[$id])) {
                return null;
            }
            [$name, $data] = $byId[$id];
            $item = \alvin0319\CustomItemLoader\CustomItemManager::getItem($name, $data);
            $decoded = json_decode($json, true);
            if (is_array($decoded) && isset($decoded["nbt_b64"]) && is_string($decoded["nbt_b64"])) {
                try {
                    $raw = base64_decode($decoded["nbt_b64"], true);
                    if ($raw !== false) {
                        $extra = (new LittleEndianNbtSerializer())->read($raw)->mustGetCompoundTag();
                        $disp = $extra->getCompoundTag("display");
                        if ($disp !== null) {
                            $n = $disp->getString("Name");
                            if ($n !== "") {
                                $item->setCustomName($n);
                            }
                            $loreTag = $disp->getListTag("Lore");
                            if ($loreTag !== null) {
                                $lore = [];
                                foreach ($loreTag->getAllValues() as $v) {
                                    $lore[] = is_string($v) ? $v : $v->getValue();
                                }
                                if ($lore !== []) {
                                    $item->setLore($lore);
                                }
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    self::logDecodeError($json, "custom_nbt:" . $e->getMessage());
                }
            }
            return $item;
        } catch (\Throwable $e) {
            self::logDecodeError($json, "custom_id:" . get_class($e) . ": " . $e->getMessage());
            return null;
        }
    }

    static function logDecodeError(string $json, string $why): void
    {
        try {
            $dir = \pocketmine\Server::getInstance()->getDataPath() . "plugin_data/StackStorage/";
            @file_put_contents($dir . "ss_decode_errors.log",
                date("c") . "\t" . $why . "\t" . substr($json, 0, 400) . "\n", FILE_APPEND);
        } catch (\Throwable) {
        }
    }

    static function placeholder(string $json): Item
    {
        $item = \pocketmine\item\VanillaItems::PAPER();
        $item->setCount(1);
        $name = "§c未復元アイテム";
        $decoded = json_decode($json, true);
        if (is_array($decoded) && isset($decoded["nbt_b64"]) && is_string($decoded["nbt_b64"])) {
            try {
                $raw = base64_decode($decoded["nbt_b64"], true);
                if ($raw !== false) {
                    $disp = (new LittleEndianNbtSerializer())->read($raw)->mustGetCompoundTag()->getCompoundTag("display");
                    if ($disp !== null) {
                        $n = $disp->getString("Name");
                        if ($n !== "") {
                            $name = "§c未復元§r " . $n;
                        }
                    }
                }
            } catch (\Throwable $e) {
            }
        }
        $item->setCustomName($name);
        $tag = $item->getNamedTag();
        $tag->setString("ss_raw_json", $json);
        $item->setNamedTag($tag);
        return $item;
    }

    static function jsonToItem(string $json): Item
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return \pocketmine\item\VanillaItems::AIR();
        }
        if (isset($decoded["id"]) && (int) $decoded["id"] === 0 && !isset($decoded["nbt_b64"]) && !isset($decoded["nbt_tag"]) && !isset($decoded["Count"])) {
            return \pocketmine\item\VanillaItems::AIR();
        }
        // 旧バージョンの保存形式: {"id":278,"damage":126,"nbt_b64":"..."}
        if (isset($decoded["nbt_b64"]) && is_string($decoded["nbt_b64"])) {
            try {
                $raw = base64_decode($decoded["nbt_b64"], true);
                if ($raw !== false) {
                    $extra = (new LittleEndianNbtSerializer())->read($raw)->mustGetCompoundTag();
                    $stack = CompoundTag::create()
                        ->setTag("id", new ShortTag((int) ($decoded["id"] ?? 0)))
                        ->setTag("Damage", new ShortTag((int) ($decoded["damage"] ?? 0)))
                        ->setTag("Count", new ByteTag(1))
                        ->setTag("tag", $extra);
                    $item = Item::nbtDeserialize($stack);
                    if ($item->getTypeId() !== 0) {
                        return $item;
                    }
                }
            } catch (\Throwable $e) {
                self::logDecodeError($json, "nbt_b64:" . get_class($e) . ": " . $e->getMessage());
            }
        }

        // 旧CustomItemLoader の数値ID → 現行カスタムアイテム
        if (isset($decoded["id"]) && is_numeric($decoded["id"])) {
            $custom = self::customItemFromLegacyId((int) $decoded["id"], $json);
            if ($custom !== null) {
                return $custom;
            }
        }

        // 旧形式（NBTなし）: {"id":3,"count":0}
        if (isset($decoded["id"]) && is_numeric($decoded["id"]) && !isset($decoded["Count"]) && !isset($decoded["nbt_tag"])) {
            try {
                $stack = CompoundTag::create()
                    ->setTag("id", new ShortTag((int) $decoded["id"]))
                    ->setTag("Damage", new ShortTag((int) ($decoded["damage"] ?? 0)))
                    ->setTag("Count", new ByteTag(1));
                $item = Item::nbtDeserialize($stack);
                if ($item->getTypeId() !== 0) {
                    return $item;
                }
            } catch (\Throwable $e) {
                self::logDecodeError($json, "legacy_id:" . get_class($e) . ": " . $e->getMessage());
            }
        }

        // Bedrock runtime id（required_item_list.json の runtime_id）からの解決
        if (isset($decoded["id"]) && is_numeric($decoded["id"])) {
            try {
                static $rtMap = null;
                if ($rtMap === null) {
                    $rtMap = [];
                    $path = \pocketmine\BEDROCK_DATA_PATH . "required_item_list.json";
                    if (is_file($path)) {
                        $d = json_decode((string) file_get_contents($path), true);
                        if (is_array($d)) {
                            foreach ($d as $name => $info) {
                                if (is_array($info) && isset($info["runtime_id"])) {
                                    $rtMap[(int) $info["runtime_id"]] = $name;
                                }
                            }
                        }
                    }
                }
                $rt = (int) $decoded["id"];
                if (isset($rtMap[$rt])) {
                    $stack = CompoundTag::create()
                        ->setString("Name", $rtMap[$rt])
                        ->setShort("Damage", (int) ($decoded["damage"] ?? 0))
                        ->setByte("Count", 1);
                    if (isset($decoded["nbt_b64"]) && is_string($decoded["nbt_b64"])) {
                        $raw = base64_decode($decoded["nbt_b64"], true);
                        if ($raw !== false) {
                            $stack->setTag("tag", (new LittleEndianNbtSerializer())->read($raw)->mustGetCompoundTag());
                        }
                    }
                    $item = Item::nbtDeserialize($stack);
                    if ($item->getTypeId() !== 0) {
                        return $item;
                    }
                }
            } catch (\Throwable $e) {
                self::logDecodeError($json, "rtid:" . get_class($e) . ": " . $e->getMessage());
            }
        }

        try {
            $itemNbt = self::jsonToNbt($decoded);
            $tag = self::toCompoundTag($itemNbt);
            $item = Item::nbtDeserialize($tag);
            if ($item->getTypeId() !== 0) {
                return $item;
            }
        } catch (\Throwable $e) {
            self::logDecodeError($json, "tree:" . get_class($e) . ": " . $e->getMessage());
        }

        // PMMP3時代の数値ID（Bedrock numeric id / PM3 block id）からの解決
        if (isset($decoded["id"]) && is_numeric($decoded["id"])) {
            static $legacyNumeric = [
                23 => "minecraft:dispenser",
                29 => "minecraft:sticky_piston",
                33 => "minecraft:piston",
                125 => "minecraft:dropper",
                251 => "minecraft:observer",
                397 => "minecraft:skull",
                513 => "minecraft:shield",
                -239 => "minecraft:target",
                -213 => "minecraft:composter",
                -195 => "minecraft:grindstone",
            ];
            $nid = (int) $decoded["id"];
            if (isset($legacyNumeric[$nid])) {
                try {
                    $stack = CompoundTag::create()
                        ->setString("Name", $legacyNumeric[$nid])
                        ->setShort("Damage", (int) ($decoded["damage"] ?? 0))
                        ->setByte("Count", 1);
                    if (isset($decoded["nbt_b64"]) && is_string($decoded["nbt_b64"])) {
                        $raw = base64_decode($decoded["nbt_b64"], true);
                        if ($raw !== false) {
                            $stack->setTag("tag", (new LittleEndianNbtSerializer())->read($raw)->mustGetCompoundTag());
                        }
                    }
                    $item = Item::nbtDeserialize($stack);
                    if ($item->getTypeId() !== 0) {
                        return $item;
                    }
                } catch (\Throwable $e) {
                    self::logDecodeError($json, "legacynum:" . get_class($e) . ": " . $e->getMessage());
                }
            }
        }

        // 読めなかったアイテムは消さずに、元のJSONを抱えたプレースホルダで保持する
        return self::placeholder($json);
    }

    static function nbtToJson(CompoundTag|ListTag $tags): array|false
    {
        $result = [];
        foreach ($tags as $key => $tag) {
            try {
                $result[$key] = match (true) {
                    $tag instanceof CompoundTag => ["nbt_tag" => NBTTag::Compound, "value" => self::nbtToJson($tag)],
                    $tag instanceof ListTag => ["nbt_tag" => NBTTag::List, "value" => self::nbtToJson($tag)],
                    $tag instanceof ByteArrayTag => ["nbt_tag" => NBTTag::ByteArray, "value" => $tag->getValue()],
                    $tag instanceof ByteTag => ["nbt_tag" => NBTTag::Byte, "value" => $tag->getValue()],
                    $tag instanceof DoubleTag => ["nbt_tag" => NBTTag::Double, "value" => $tag->getValue()],
                    $tag instanceof FloatTag => ["nbt_tag" => NBTTag::Float, "value" => $tag->getValue()],
                    $tag instanceof IntArrayTag => ["nbt_tag" => NBTTag::IntArray, "value" => $tag->getValue()],
                    $tag instanceof IntTag => ["nbt_tag" => NBTTag::Int, "value" => $tag->getValue()],
                    $tag instanceof LongTag => ["nbt_tag" => NBTTag::Long, "value" => $tag->getValue()],
                    $tag instanceof ShortTag => ["nbt_tag" => NBTTag::Short, "value" => $tag->getValue()],
                    $tag instanceof StringTag => ["nbt_tag" => NBTTag::String, "value" => $tag->getValue()],
                };
            } catch (UnhandledMatchError $error) {
                StackStoragePlugin::$instance->getLogger()->error($error->getMessage());
                StackStoragePlugin::$instance->getLogger()->error($error->getFile());
                return false;
            }
        }
        return $result;
    }

    /**
     * @param array $tags
     * @return Tag[]|false
     */
    static function jsonToNbt(array $tags): array|false
    {
        $result = [];
        foreach ($tags as $key => $array) {
            if (!is_array($array) || !isset($array["nbt_tag"])) {
                continue;
            }
            try {
                $tag = match ($array["nbt_tag"]) {
                    NBTTag::Compound->value => self::toCompoundTag(self::jsonToNbt($array["value"])),
                    NBTTag::List->value => new ListTag(self::jsonToNbt($array["value"])),
                    NBTTag::ByteArray->value => new ByteArrayTag($array["value"]),
                    NBTTag::Byte->value => new ByteTag($array["value"]),
                    NBTTag::Double->value => new DoubleTag($array["value"]),
                    NBTTag::Float->value => new FloatTag($array["value"]),
                    NBTTag::IntArray->value => new IntArrayTag($array["value"]),
                    NBTTag::Int->value => new IntTag($array["value"]),
                    NBTTag::Long->value => new LongTag($array["value"]),
                    NBTTag::Short->value => new ShortTag($array["value"]),
                    NBTTag::String->value => new StringTag($array["value"]),
                };
                $result[$key] = $tag;
            } catch (UnhandledMatchError $error) {
                StackStoragePlugin::$instance->getLogger()->error($error->getMessage());
                StackStoragePlugin::$instance->getLogger()->error($error->getFile());
                return false;
            }
        }
        return $result;
    }

    static function toCompoundTag(array $array): CompoundTag
    {
        $compound = new CompoundTag();
        foreach ($array as $key => $tag) {
            $compound->setTag($key, $tag);
        }
        return $compound;
    }
}
