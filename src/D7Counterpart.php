<?php

namespace Drupal\osu_cas_site_sync;

use Drupal\Core\Database\Connection;
use Drupal\Core\Site\Settings;
use Drupal\node\NodeInterface;

/**
 * Resolves the D7 page a D10 page came from.
 *
 * Most content came from the agsci D7 site, which sits behind one preview
 * hostname (the block's base URL) and kept its node ids. Two sources differ:
 *
 * - MMI content came from the mmi D7 site, with a fixed nid offset.
 * - The lab sites (Ecohydrology, Bionaz Lab, Garcia Lab) came from the D7
 *   Labs site, one hostname per lab, and were imported with new node ids;
 *   the labs_import_map table records the D7 node id of each.
 *
 * Used by the block (the page being viewed) and the step controller (the
 * page being stepped to), so both name the same address.
 */
class D7Counterpart {

  /**
   * The MMI domain id: its content syncs against the mmi D7 site.
   */
  const MMI_DOMAIN_ID = 'mmi_oregonstate_edu';

  /**
   * The mmi D7 site's base URL.
   */
  const MMI_D7_BASE_URL = 'https://mmi.oregonstate.edu';

  /**
   * The MMI migration's nid offset (MmiNidOffset::OFFSET, without the
   * module dependency).
   */
  const MMI_NID_OFFSET = 400000;

  /**
   * Lab domains: domain id => [import map key, D7 base URL].
   *
   * Each lab's D7 site answers on the lab's live hostname until that lab is
   * cut over. After a cutover, point the lab at wherever its D7 copy then
   * lives with $settings['osu_cas_site_sync_d7_bases'][<domain id>].
   */
  const LABS = [
    'ecohydrology_oregonstate_edu' => ['ecohydrology', 'https://ecohydrology.oregonstate.edu'],
    'bionaz_anrs_oregonstate_edu' => ['bionaz', 'https://bionaz.anrs.oregonstate.edu'],
    'garcia_fw_oregonstate_edu' => ['garcia', 'https://garcia.fw.oregonstate.edu'],
  ];

  /**
   * The table the labs import records its D7 ids in.
   */
  const LABS_MAP_TABLE = 'labs_import_map';

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * Whether each looked-up table exists, keyed by table name.
   *
   * @var bool[]
   */
  protected $tables = [];

  /**
   * Constructs a new D7Counterpart.
   */
  public function __construct(Connection $database) {
    $this->database = $database;
  }

  /**
   * Returns the D7 base URL of a domain that has its own D7 site.
   *
   * @param string|null $domain_id
   *   A domain id.
   *
   * @return string|null
   *   The base URL without trailing slash, or NULL when the domain's content
   *   came from the agsci D7 site (the block's configured base URL).
   */
  public function baseForDomain(?string $domain_id): ?string {
    if ($domain_id === NULL) {
      return NULL;
    }
    $overrides = Settings::get('osu_cas_site_sync_d7_bases', []);
    if (!empty($overrides[$domain_id])) {
      return rtrim($overrides[$domain_id], '/');
    }
    if ($domain_id === self::MMI_DOMAIN_ID) {
      return self::MMI_D7_BASE_URL;
    }
    return self::LABS[$domain_id][1] ?? NULL;
  }

  /**
   * Resolves the D7 counterpart of a node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   * @param string|null $domain_id
   *   The domain the node is being viewed on, when known. A profile or
   *   publication shared with a lab is its lab copy there and its agsci
   *   original everywhere else.
   *
   * @return array
   *   - base: the D7 base URL, or NULL for the block's configured one.
   *   - path: the path on that site, with leading slash.
   */
  public function forNode(NodeInterface $node, ?string $domain_id = NULL): array {
    $nid = (int) $node->id();
    $source = $node->hasField('field_domain_source') ? $node->get('field_domain_source')->target_id : NULL;

    // Labs: by the D7 node id the import recorded. People were nodes on the
    // Labs site, so a lab profile is a node there too.
    foreach (array_unique(array_filter([$domain_id, $source])) as $candidate) {
      if (!isset(self::LABS[$candidate])) {
        continue;
      }
      $row = $this->labRow(self::LABS[$candidate][0], $nid);
      if ($row) {
        return [
          'base' => $this->baseForDomain($candidate),
          // A page the import generated has no D7 original: the lab's home.
          'path' => $row->d7_type === 'node' ? '/node/' . (int) $row->d7_id : '/',
        ];
      }
    }

    // MMI: the canonical domain is the signal, every MMI-migrated node sets
    // field_domain_source to the mmi domain.
    $is_mmi = $source === self::MMI_DOMAIN_ID;
    $base = $is_mmi ? $this->baseForDomain(self::MMI_DOMAIN_ID) : NULL;

    // Profiles were migrated from D7 user accounts, so the D7 counterpart of
    // a profile node is the user page (/user/<uid>), not this node's path.
    if ($node->bundle() === 'osu_profile') {
      $uid = $this->sourceId($is_mmi ? 'migrate_map_mmi_profiles' : 'migrate_map_upgrade_d7_user_to_profile', $nid);
      if ($uid) {
        return ['base' => $base, 'path' => '/user/' . $uid];
      }
    }

    // /node/NID, never the alias: the same alias can exist on several
    // domains, and on the single D7 site it resolves to whichever node
    // happens to own it. MMI nids carry the migration's +400000 offset
    // (profile nodes are auto-assigned below it and resolve to /user/<uid>
    // above); the D7 site knows the original.
    return [
      'base' => $base,
      'path' => '/node/' . ($is_mmi && $nid >= self::MMI_NID_OFFSET ? $nid - self::MMI_NID_OFFSET : $nid),
    ];
  }

  /**
   * Finds the labs import row of a node for one lab.
   *
   * @return object|null
   *   The row (d7_type, d7_id), preferring a D7 node over a generated page.
   */
  protected function labRow(string $lab, int $nid): ?object {
    if (!$this->tableExists(self::LABS_MAP_TABLE)) {
      return NULL;
    }
    $row = $this->database->select(self::LABS_MAP_TABLE, 'm')
      ->fields('m', ['d7_type', 'd7_id'])
      ->condition('lab', $lab)
      ->condition('entity_type', 'node')
      ->condition('entity_id', $nid)
      ->condition('d7_type', ['node', 'generated'], 'IN')
      ->orderBy('d7_type', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchObject();
    return $row ?: NULL;
  }

  /**
   * Resolves the source id a node was migrated from, through a migrate map.
   */
  protected function sourceId(string $table, int $nid): ?int {
    if (!$this->tableExists($table)) {
      return NULL;
    }
    $id = $this->database->select($table, 'm')
      ->fields('m', ['sourceid1'])
      ->condition('destid1', $nid)
      ->execute()
      ->fetchField();
    return $id ? (int) $id : NULL;
  }

  /**
   * Whether a table exists, remembered for the request.
   */
  protected function tableExists(string $table): bool {
    return $this->tables[$table] ??= $this->database->schema()->tableExists($table);
  }

}
