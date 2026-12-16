<?php

/**
 * @file
 * A helper class for Elasticsearch proxy code.
 *
 * Indicia, the OPAL Online Recording Toolkit.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * any later version.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see http://www.gnu.org/licenses/gpl.html.
 *
 * @license http://www.gnu.org/licenses/gpl.html GPL 3.0
 * @link https://github.com/indicia-team/client_helpers
 */

use Firebase\JWT\JWT;
use IForm\IndiciaConversions;

/**
 * Exception class for request abort.
 */
class ElasticsearchProxyAbort extends Exception {
}

/**
 * Helper class with library functions to support Elasticsearch proxying.
 */
class ElasticsearchProxyHelper {

  /**
   * Elasticsearch config.
   *
   * @var array
   */
  public static $config;

  /**
   * Track if filter applied specifies confidential flag.
   *
   * If not specified, then code can apply a default confidential=f filter.
   *
   * @var bool
   */
  private static $confidentialFilterApplied = FALSE;

  /**
   * Track if filter applied specifies release_status flag.
   *
   * If not specified, then code can apply a default release_status=R filter.
   *
   * @var bool
   */
  private static $releaseStatusFilterApplied = FALSE;

  /**
   * If a filter is selected in a permissionFilters control, apply scope.
   *
   * E.g. if a verification filter selected, apply the verification scope.
   *
   * @var int
   *   Filter ID.
   */
  private static $setScopeUsingFilter;

  /**
   * Cache the availability of elasticsearch.
   *
   * @var bool
   */
  private static $esAvailable = NULL;

  /**
   * Route into the functions provided by the proxy.
   *
   * @param string $method
   *   Method name.
   * @param int $nid
   *   Node ID.
   *
   * @return mixed
   *   JSON (as object or string, whichever is more efficient).
   */
  public static function callMethod($method, $nid) {
    self::$config = hostsite_get_es_config($nid);
    if (empty(self::$config['es']['endpoint']) ||
        (self::$config['es']['auth_method'] === 'directClient' && (empty(self::$config['es']['user']) || empty(self::$config['es']['secret'])))) {
      throw new ElasticsearchProxyAbort('Method not allowed as server configuration incomplete', 405);
    }

    switch ($method) {
      case 'attrs':
        return self::proxyAttrDetails($nid);

      case 'comments':
        return self::proxyComments($nid);

      case 'doesUserSeeNotifications':
        return self::proxyDoesUserSeeNotifications($nid);

      case 'download':
        return self::proxyDownload($nid);

      case 'mediaAndComments':
        return self::proxyMediaAndComments($nid);

      case 'rawsearch':
        return self::proxyRawsearch();

      case 'searchbyparams':
        return self::proxySearchByParams($nid);

      case 'verifyall':
        return self::proxyVerifyAll($nid);

      case 'verifyspreadsheet':
        return self::proxyVerifySpreadsheet($nid);

      case 'verifyids':
        return self::proxyVerifyIds();

      case 'verificationQueryEmail':
        return self::proxyVerificationQueryEmail();

      case 'redetall':
        return self::proxyRedetAll($nid);

      case 'redetids':
        return self::proxyRedetIds();

      case 'saveLinkedLocation':
        return self::proxySaveLinkedLocation($nid);

      case 'bulkmoveall':
        return self::proxyBulkMoveAll($nid);

      case 'bulkmoveids':
        return self::proxyBulkMoveIds($nid);

      case 'bulkeditall':
        return self::proxyBulkEditAll($nid);

      case 'bulkeditids':
        return self::proxyBulkEditIds($nid);

      case 'bulkeditpreview':
        return self::proxyBulkEditPreview();

      case 'clearcustomresults':
        return self::proxyClearCustomResults($nid);

      case 'runcustomruleset':
        return self::proxyRunCustomRuleset($nid);

      case 'getLocationBoundaryGeom':
        return self::getLocationBoundaryGeom($nid);

      case 'getUserFilterMapOverlays':
        return self::getUserFilterMapOverlays($nid);

      default:
        throw new ElasticsearchProxyAbort('Method not found', 404);
    }
  }

  /**
   * Checks whether the configured Elasticsearch endpoint is reachable.
   *
   * Performs a lightweight HTTP HEAD request to the Elasticsearch service
   * and caches the result for the duration of the request to avoid repeated
   * checks.
   *
   * @return bool
   *   TRUE if the Elasticsearch endpoint is reachable, FALSE otherwise.
   */
  public static function isEsAvailable(): bool {
    if (self::$esAvailable !== NULL) {
      return self::$esAvailable;
    }

    $url = self::getEsUrl();

    if (empty($url)) {
      return self::$esAvailable = FALSE;
    }

    $ch = curl_init();

    curl_setopt_array($ch, [
      CURLOPT_URL => $url,
      CURLOPT_RETURNTRANSFER => TRUE,
      // This is a HEAD request just to check status.
      CURLOPT_NOBODY => TRUE,
      CURLOPT_TIMEOUT => 3,
      CURLOPT_CONNECTTIMEOUT => 2,
      CURLOPT_SSL_VERIFYPEER => TRUE,
      CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    // Set up HTTP headers for authentication.
    curl_setopt($ch, CURLOPT_HTTPHEADER, self::getHttpRequestHeaders(self::$config));

    curl_exec($ch);

    if (curl_errno($ch)) {
      // Return and cache the result.
      hostsite_log('error', 'Elasticsearch availability check failed: @error', [
        '@error' => curl_error($ch),
      ]);
      return self::$esAvailable = FALSE;
    }

    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    // Treat 2xx-4xx as reachable, 5xx as unavailable.
    $result = ($status >= 200 && $status < 500);
    if (!$result) {
      hostsite_log('error', 'Elasticsearch availability check returned HTTP status: @status', [
        '@status' => $status,
      ]);
    }

    return self::$esAvailable = $result;
  }

  /**
   * Retrieve the Elasticsearch endpoint to use.
   *
   * @return string
   *   The endpoint name (e.g. es-occurrences).
   */
  private static function getEsEndpoint() {
    // Request can modify the endpoint, but only if on a list of allowed
    // endpoints.
    if (!empty($_GET['endpoint']) && !empty(self::$config['es']['alternative_endpoints'])
        && in_array($_GET['endpoint'], helper_base::explode_lines(self::$config['es']['alternative_endpoints']))) {
      return $_GET['endpoint'];
    }
    else {
      return self::$config['es']['endpoint'];
    }
  }

  /**
   * Returns the URL required to call the Elasticsearch service.
   *
   * @return string
   *   URL.
   */
  private static function getEsUrl() {
    $endpoint = self::getEsEndpoint();
    return self::$config['indicia']['base_url'] . "index.php/services/rest/$endpoint";
  }

  /**
   * Ajax method which echoes custom attribute data to the client.
   *
   * At the moment, this info is built from the Indicia warehouse, not
   * Elasticsearch.
   *
   * @param int $nid
   *   Node ID to obtain connection info from.
   *
   * @return array
   *   Attribute details associative array.
   */
  private static function proxyAttrDetails($nid) {
    iform_load_helpers(['report_helper']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    $options = [
      'dataSource' => 'reports_for_prebuilt_forms/dynamic_elasticsearch/record_details',
      'readAuth' => $readAuth,
      // @todo Sharing should be dynamically set in a form parameter (use $nid param).
      'sharing' => 'verification',
      'extraParams' => ['occurrence_id' => $_GET['occurrence_id']],
    ];
    $reportData = report_helper::get_report_data($options);
    // Convert the output to a structured JSON object, including fresh read
    // auth tokens.
    $data = ['auth' => $readAuth];
    // Organise some attributes by system function, so we can make output
    // consistent.
    $sysFuncAttrs = [];
    $sysFuncList = [
      'Additional occurrence' => [
        'behaviour',
        'certainty',
        'reproductive_condition',
        'sex_stage_count',
        'sex',
        'stage',
        'sex_stage',
      ],
      'Additional sample' => ['biotope'],
    ];
    foreach ($reportData as $key => $attribute) {
      if (isset($sysFuncList[$attribute['attribute_type']])
          && in_array($attribute['system_function'], $sysFuncList[$attribute['attribute_type']])) {
        $sysFuncAttrs[$attribute['system_function']] = $attribute;
        unset($reportData[$key]);
      }
    }
    // Now build the special system function output first.
    foreach ($sysFuncList as $heading => $sysFuncs) {
      $headingData = [];
      foreach ($sysFuncs as $sysFunc) {
        if (isset($sysFuncAttrs[$sysFunc])) {
          $headingData[] = [
            'caption' => $sysFuncAttrs[$sysFunc]['caption'],
            'value' => $sysFuncAttrs[$sysFunc]['value'],
            'system_function' => $sysFuncAttrs[$sysFunc]['system_function'],
          ];
        }
      }
      if (!empty($headingData)) {
        $data["$heading attributes"] = $headingData;
      }
    }
    // Now the rest.
    foreach ($reportData as $attribute) {
      if (!empty($attribute['value'])) {
        if (!isset($data[$attribute['attribute_type'] . ' attributes'])) {
          $data[$attribute['attribute_type'] . ' attributes'] = [];
        }
        $data[$attribute['attribute_type'] . ' attributes'][] = [
          'caption' => $attribute['caption'],
          'value' => $attribute['value'],
          'system_function' => $attribute['system_function'],
        ];
      }
      elseif ($attribute['attribute_type'] === 'Output geom') {
        $data['public_geom'] = $attribute['raw_value'];
      }
    }
    return $data;
  }

  /**
   * Provides information on a user's ability to see notifications.
   *
   * Used when querying records for verification.
   *
   * @param int $nid
   *   Node ID.
   *
   * @return array
   *   Data to return, containing a messsage indicating the information
   *   requested.
   */
  private static function proxyDoesUserSeeNotifications($nid) {
    iform_load_helpers(['VerificationHelper']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    return [
      'message' => 'OK',
      'result' => VerificationHelper::doesUserSeeNotifications($readAuth, $_GET['user_id']),
    ];
  }

  /**
   * Ajax handler for the [recordDetails] comments tab.
   *
   * @param int $nid
   *   Node ID to obtain connection info from.
   *
   * @return array
   *   Comments data array loaded from the report.
   *
   * @todo Consider switch to using VerificationHelper::getComments().
   */
  private static function proxyComments($nid) {
    iform_load_helpers(['report_helper']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    $options = [
      'dataSource' => 'reports_for_prebuilt_forms/verification_5/occurrence_comments_and_dets',
      'readAuth' => $readAuth,
      // @todo Sharing should be dynamically set in a form parameter (use $nid param).
      'sharing' => 'verification',
      'extraParams' => [
        'occurrence_id' => $_GET['occurrence_id'],
      ],
    ];
    $reportData = report_helper::get_report_data($options);
    return $reportData;
  }

  /**
   * A search proxy that processes Indicia search info to ES.
   *
   * @param int $nid
   *   Node ID.
   *
   * @return string
   *   JSON string data returned by Elasticsearch.
   */
  private static function proxySearchByParams($nid) {
    iform_load_helpers(['helper_base']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    self::checkPermissionsFilter($_POST, $readAuth, $nid);
    $url = self::getEsUrl() . '/_search';
    $query = self::buildEsQueryFromRequest($_POST);
    return self::curlPost($url, $query);
  }

  /**
   * A search proxy that passes through the data as is.
   *
   * Should only be used with aggregations where the size parameter is zero to
   * avoid permissions issues, as it does not apply the basic permissions
   * filter. For example a report page that shows "my records" may also include
   * aggregated data across the entire dataset which is not limited by the page
   * permissions.
   *
   * @return string
   *   JSON string data returned by Elasticsearch.
   */
  private static function proxyRawsearch() {
    iform_load_helpers(['helper_base']);
    if (self::containsTopHitsAggregation($_POST)) {
      throw new ElasticsearchProxyAbort('top_hits aggregations are not supported for rawsearch endpoint', 400);
    }
    $url = self::getEsUrl() . '/_search';
    $query = array_merge($_POST);
    $query['size'] = 0;
    return self::curlPost($url, $query);
  }

  /**
   * A search proxy that handles build of a CSV download file.
   *
   * @return string
   *   JSON string, describing the download process in an object.
   */
  private static function proxyDownload($nid) {
    $isScrollToNextPage = array_key_exists('scroll_id', $_GET);
    if (!$isScrollToNextPage) {
      iform_load_helpers(['helper_base']);
      $conn = iform_get_connection_details($nid);
      $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
      self::checkPermissionsFilter($_POST, $readAuth, $nid);
    }
    $url = self::getEsUrl() . '/_search?' . self::getPassThroughUrlParams(['format' => 'csv'], [
      'aggregation_type',
      'uniq_id',
      'state',
    ]);
    if (isset($_GET['aggregation_type']) && isset($_GET['uniq_id']) && isset($_GET['state'])) {
      // Pass through parameters for aggregation download file chunking.
      $url .= "&aggregation_type=$_GET[aggregation_type]";
      $url .= "&uniq_id=$_GET[uniq_id]";
      $url .= "&state=$_GET[state]";
    }
    else {
      // Download will use Elasticsearch scroll if doing documents.
      $url .= '&scroll';
      if ($isScrollToNextPage) {
        $url .= '&scroll_id=' . $_GET['scroll_id'];
      }
    }
    $query = self::buildEsQueryFromRequest($_POST);
    return self::curlPost($url, $query);
  }

  /**
   * Proxy method to retrieve media and comments for emails.
   *
   * When an email is sent to query a record, the comments and media are
   * injected into the HTML. Echoes an array with a media entry and a comments
   * entry, both containing the required HTML.
   *
   * @return array
   *   Media and comments data.
   */
  private static function proxyMediaAndComments($nid) {
    iform_load_helpers(['VerificationHelper']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    $params = array_merge(['sharing' => 'verification'], hostsite_get_node_field_value($nid, 'params'));
    $includeInfo = empty($_GET['include_info']) || $_GET['include_info'] !== 'f';
    return [
      'media' => VerificationHelper::getMedia(
        $readAuth,
        $params,
        $_GET['occurrence_id'],
        $_GET['sample_id'],
        $includeInfo
      ),
      'comments' => VerificationHelper::getComments(
        $readAuth,
        $params,
        $_GET['occurrence_id'],
        TRUE
      ),
    ];
  }

  /**
   * Proxy method that receives a list of IDs to verify in Elastic.
   *
   * Used by the verification system when in checklist mode to allow setting a
   * comment and status on multiple records in one go.
   */
  private static function proxyVerifyIds() {
    if (empty(self::$config['es']['warehouse_prefix'])) {
      throw new ElasticsearchProxyAbort('Method not allowed as server configuration incomplete', 405);
    }
    $statuses = $_POST['doc']['identification'] ?? [];
    return self::internalModifyListOnEs(
      $_POST['ids'],
      $statuses,
      $_POST['doc']['metadata']['website']['id'] ?? NULL
    );
  }

  /**
   * Retrieve the list of occurrence IDs for an ES filter.
   *
   * @return array
   *   List of occurrence IDs.
   */
  private static function getOccurrenceIdsFromFilter($nid, $filter) {
    iform_load_helpers(['helper_base']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    self::checkPermissionsFilter($filter, $readAuth, $nid);
    $url = self::getEsUrl() . '/_search';
    $query = self::buildEsQueryFromRequest($filter);
    // Limit response for efficiency.
    $_GET['filter_path'] = 'hits.hits._source.id';
    // Maximum 10000.
    $query['size'] = 10000;
    $r = self::curlPost($url, $query);
    $esResponse = json_decode($r);
    unset($_GET['filter_path']);
    $ids = [];
    foreach ($esResponse->hits->hits as $item) {
      $ids[] = $item->_source->id;
    }
    return $ids;
  }

  /**
   * Retrieve a page of occurrence IDs for an ES filter.
   *
   * Similar to getOccurrenceIdsFromFilter but retrieves a smaller batch of
   * record IDs, with search_after information that can be used in the next
   * request in order to paginate through the data. Ensures each batch of
   * records is divided on a sample ID (event.event_id) boundary so that
   * checks for complete samples don't fail.
   *
   * @param int $nid
   *   Node ID.
   * @param array $filter
   *   Filted definition.
   * @param array $searchAfter
   *   Values to pass to the search_after option on ES, in order to request the
   *   next page of data, or NULL for the first page.
   *
   * @return array
   *   Associative array containing a search_after property to be used in the
   *   next request and and ids property containing a list of occurrence IDs.
   */
  private static function getOccurrenceIdPageFromFilter($nid, $filter, $searchAfter) {
    iform_load_helpers(['helper_base']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    self::checkPermissionsFilter($filter, $readAuth, $nid);
    $url = self::getEsUrl() . '/_search';
    $query = self::buildEsQueryFromRequest($filter);
    $query['sort'] = [
      ['event.event_id' => 'asc'],
      ['id' => 'asc'],
    ];
    if ($searchAfter) {
      $query['search_after'] = $searchAfter;
    }
    // Limit response for efficiency.
    $_GET['filter_path'] = 'hits.hits._source.id,hits.hits._source.event.event_id';
    // Maximum 1000 - should be more than the max size of a sample.
    $query['size'] = 1000;
    $r = self::curlPost($url, $query);
    $esResponse = json_decode($r);
    unset($_GET['filter_path']);
    if (empty($esResponse->hits) || empty($esResponse->hits->hits)) {
      return ['ids' => []];
    }
    if (count($esResponse->hits->hits) >= $query['size']) {
      // Find the last event_id as we need to skip records for this sample, in
      // case there is a paging split within the sample.
      $lastEventId = $esResponse->hits->hits[count($esResponse->hits->hits) - 1]->_source->event->event_id;
    }
    else {
      // Set dummy value to disable event ID filter, as all remaining records
      // have been found.
      $lastEventId = -1;
    }
    $ids = [];
    $searchAfter = [];
    foreach ($esResponse->hits->hits as $item) {
      if ($item->_source->event->event_id !== $lastEventId) {
        $ids[] = $item->_source->id;
        $searchAfter = [$item->_source->event->event_id, $item->_source->id];
      }
    }
    return [
      'ids' => $ids,
      'search_after' => $searchAfter,
    ];
  }

  /**
   * Apply verification or redet action to all records in the current filter.
   *
   * @param int $nid
   *   Node ID.
   * @param array $statuses
   *   Record status data to update.
   * @param int $websiteIdToModify
   *   Set to 0 if clearing the website ID as a temporary measure to disable
   *   records after redetermination, until Logstash fills in the taxonomy
   *   again.
   *
   * @return array
   *   Batch result containing the number of updated records and, when more
   *   records remain, the search_after values for the next batch.
   */
  private static function processWholeEsFilter($nid, array $statuses, $websiteIdToModify = NULL) {
    if (empty(self::$config['es']['warehouse_prefix'])) {
      throw new ElasticsearchProxyAbort('Method not allowed as server configuration incomplete', 405);
    }
    if (empty($_POST['website_id'])) {
      throw new ElasticsearchProxyAbort('Missing website_id parameter', 400);
    }
    $batchInfo = self::getOccurrenceIdPageFromFilter(
      $nid,
      $_POST['occurrence:idsFromElasticFilter'],
      $_POST['search_after'] ?? NULL,
    );

    if (empty($batchInfo['ids'])) {
      return ['updated' => 0];
    }

    $ids = $batchInfo['ids'];

    self::internalModifyListOnEs($ids, $statuses, $websiteIdToModify);
    try {
      self::updateWarehouseVerificationAction($ids, $nid);
    }
    catch (Exception $e) {
      throw new ElasticsearchProxyAbort('Error whilst updating warehouse records: ' . $e->getMessage(), 500);
    }
    $result = [
      'updated' => count($ids),
    ];
    if (!empty($batchInfo['search_after'])) {
      $result['search_after'] = $batchInfo['search_after'];
    }
    return $result;
  }

  /**
   * Proxy method to apply verification change to entire results set.
   *
   * Uses a filter definition passed in the post to retrieve the records from
   * ES then applies the decision to all aof them.
   *
   * @return array
   *   Data to return from the proxy request, including the number of updated
   *   records.
   */
  private static function proxyVerifyAll($nid) {
    $statuses = [
      'verification_status' => $_POST['occurrence:record_status'],
      'verification_substatus' => empty($_POST['occurrence:record_substatus']) ? 0 : $_POST['occurrence:record_substatus'],
    ];
    return self::processWholeEsFilter($nid, $statuses);
  }

  /**
   * Applies an uploaded spreadsheet containing verification decisions.
   *
   * Forwards the spreadsheet to the /occurrences/verify-spreadsheet end-point,
   * applying the decisons to the records on the warehouse. The client JS code
   * should call this multiple times, the first time with the file in a POSTed
   * field called decisions, then subsequently send back the fileId (returned
   * in the response metadata). This will process the file in chunks, which
   * should continue until the response contains state=done.
   */
  private static function proxyVerifySpreadsheet($nid) {
    iform_load_helpers(['helper_base']);
    $url = self::$config['indicia']['base_url'] . 'index.php/services/rest/occurrences/verify-spreadsheet';
    $indiciaUserId = (int) hostsite_get_user_field('indicia_user_id', 0);
    $drupalUserId = (int) hostsite_get_user_field('id', 0);

    if (empty(self::$config['es']['endpoint'])
        || empty(self::$config['es']['warehouse_prefix'])) {
      throw new ElasticsearchProxyAbort('Method not allowed as server configuration incomplete', 405);
    }

    if (isset($_FILES['decisions'])) {
      // Initial file upload.
      $file = $_FILES['decisions'];
      $payload = [
        'decisions' => curl_file_create($file['tmp_name'], $file['type'], $file['name']),
        'filter_id' => $_POST['filter_id'],
        'user_id' => $indiciaUserId,
        'es_endpoint' => self::$config['es']['endpoint'],
        'id_prefix' => self::$config['es']['warehouse_prefix'],
      ];
    }
    else {
      if (!empty($_POST['fileId'])) {
        // Subsequent processing request.
        $fileId = $_POST['fileId'];
        if (!is_string($fileId)) {
          throw new ElasticsearchProxyAbort('Invalid spreadsheet fileId parameter', 400);
        }
        $cacheKey = [
          'iform_verify_spreadsheet' => $fileId,
        ];
        $ownership = helper_base::cacheGet($cacheKey);
        $ownership = $ownership === FALSE ? FALSE : json_decode($ownership, TRUE);
        if (!is_array($ownership)
            || $ownership['nid'] !== (int) $nid
            || $ownership['drupal_user_id'] !== $drupalUserId
            || $ownership['indicia_user_id'] !== $indiciaUserId) {
          throw new ElasticsearchProxyAbort('Spreadsheet upload not found or not owned by the current user', 403);
        }
        $payload = [
          'fileId' => $fileId,
        ];
      }
    }
    if (!isset($payload)) {
      throw new ElasticsearchProxyAbort('Missing decisions file or fileId parameter', 400);
    }
    $response = self::curlPost($url, $payload, [], TRUE);

    if (isset($_FILES['decisions'])) {
      $metadata = json_decode($response, TRUE);
      if (is_array($metadata) && !empty($metadata['fileId'])) {
        helper_base::cacheSet(
          [
            'iform_verify_spreadsheet' => $metadata['fileId'],
          ],
          json_encode([
            'nid' => (int) $nid,
            'drupal_user_id' => $drupalUserId,
            'indicia_user_id' => $indiciaUserId,
          ]),
          3600
        );
      }
    }
    return $response;
  }

  /**
   * Proxy method that receives a list of IDs to redet in Elastic.
   *
   * Used by the verification system when in checklist mode to allow setting a
   * redetermination on multiple records in one go.
   */
  private static function proxyRedetIds() {
    if (empty(self::$config['es']['warehouse_prefix'])) {
      throw new ElasticsearchProxyAbort('Method not allowed as server configuration incomplete', 405);
    }
    // Set website ID to 0, basically disabling the ES copy of the record until
    // a proper update with correct taxonomy information comes through.
    return self::internalModifyListOnEs($_POST['ids'], [], 0);
  }

  /**
   * Proxy method that redetermines all records in the current filter.
   */
  private static function proxyRedetAll($nid) {
    // Set website ID to 0, basically disabling the ES copy of the record until
    // a proper update with correct taxonomy information comes through.
    return self::processWholeEsFilter($nid, [], 0);
  }

  /**
   * Proxy method allowing verifiers to link a record to a specified boundary.
   */
  private static function proxySaveLinkedLocation($nid) {
    iform_load_helpers(['helper_base']);
    if ($_POST['mode'] === 'table') {
      $ids = self::getOccurrenceIdsFromFilter($nid, $_POST['idsFromElasticFilter']);
    }
    else {
      $ids = $_POST['todoListInfo']['ids'];
    }
    $conn = iform_get_connection_details($nid);
    $data = [
      'website_id' => $conn['website_id'],
      'user_id' => hostsite_get_user_field('indicia_user_id'),
      'occurrence_ids' => implode(',', $ids),
      'location_id' => $_POST['location_id'],
      'location_type_id' => $_POST['location_type_id'],
    ];
    $auth = helper_base::get_read_write_auth($conn['website_id'], $conn['password']);
    $request = helper_base::$base_url . "index.php/services/data_utils/force_linked_location";
    $postargs = helper_base::array_to_query_string(array_merge($data, $auth['write_tokens']), TRUE);
    $response = helper_base::http_post($request, $postargs, FALSE);
    return json_decode($response['output'], TRUE);
  }

  /**
   * Proxy method to send an email querying a record.
   */
  private static function proxyVerificationQueryEmail() {
    $emailBody = $_POST['body'];
    // Format correct HTML.
    $emailBody = str_replace("\n", '<br/>', $emailBody);
    // Send email. Depends upon settings in php.ini being correct.
    $success = hostsite_send_email($_POST['to'], $_POST['subject'], $emailBody);

    return [
      'message' => $success ? 'OK' : 'Fail',
      'code' => $success ? 200 : 500,
    ];
  }

  /**
   * Creates a query string for the URL to pass through.
   *
   * Only passes through parameters in $_GET where the key matches one of the
   * provided.
   *
   * @param array $default
   *   List of paramaters that should appear in the query string no matter
   *   what.
   * @param array $params
   *   Names of $_GET keys that will be copied into the resulting query string
   *   if provided.
   */
  private static function getPassThroughUrlParams(array $default, array $params) {
    $query = $default;
    foreach ($params as $param) {
      if (!empty($_GET[$param])) {
        $query[$param] = $_GET[$param];
      }
    }
    return http_build_query($query);
  }

  /**
   * Apply verification result to a list of occurrences on ES.
   *
   * Used by both update for multi-select checkboxes and the entire data table.
   *
   * @param array $ids
   *   List of occurrence IDs.
   * @param array $statuses
   *   Status data to apply (verification_status, verification_substatus,
   *   query).
   * @param int $websiteIdToModify
   *   If changing the website ID (i.e. setting to 0 to temporarily hide the
   *   record), set it here.
   *
   * @return array
   *   Array containing the number of records updated, total records, version
   *   conflicts, and failures.
   */
  private static function internalModifyListOnEs(array $ids, array $statuses, $websiteIdToModify) {
    $url = self::getEsUrl() . "/_update_by_query";
    $scripts = [];
    $scriptParams = [];
    if (!empty($statuses['verification_status'])) {
      $scripts[] = 'ctx._source.identification.verification_status = params.verification_status';
      $scriptParams['verification_status'] = $statuses['verification_status'];
    }
    if (!empty($statuses['verification_substatus'])) {
      $scripts[] = 'ctx._source.identification.verification_substatus = params.verification_substatus';
      $scriptParams['verification_substatus'] = $statuses['verification_substatus'];
    }
    if (!empty($statuses['query'])) {
      $scripts[] = 'ctx._source.identification.query = params.query';
      $scriptParams['query'] = $statuses['query'];
    }
    if ($websiteIdToModify !== NULL) {
      $scripts[] = 'ctx._source.metadata.website.id = params.website_id';
      $scriptParams['website_id'] = $websiteIdToModify;
    }
    if (empty($scripts)) {
      throw new Exception('Unsupported field for update. ' . var_export($_POST['doc'], TRUE));
    }
    $_ids = [];
    // Convert Indicia IDs to the document _ids for ES. Also make a 2nd version
    // for full precision copies of sensitive records.
    foreach ($ids as $id) {
      $_ids[] = self::$config['es']['warehouse_prefix'] . $id;
      $_ids[] = self::$config['es']['warehouse_prefix'] . "$id!";
    }
    $doc = [
      'script' => [
        'source' => implode('; ', $scripts),
        'params' => $scriptParams,
        'lang' => 'painless',
      ],
      'query' => [
        'terms' => [
          '_id' => $_ids,
        ],
      ],
    ];
    // Update index and overwrite update conflicts.
    $r = self::curlPost($url, $doc, [
      'conflicts' => 'proceed',
    ]);
    $rObj = json_decode($r);
    // Since the verification alias can only see 1 copy of each record (e.g.
    // full precision), the total in the response will correspond to the number
    // of occurrences updated.
    return [
      'updated' => $rObj->updated,
      'total' => $rObj->total,
      'version_conflicts' => $rObj->version_conflicts,
      'failures' => $rObj->failures,
    ];
  }

  /**
   * When updating an entire ES filter result, also update the warehouse.
   *
   * Since we want to be sure that the warehouse update changes exactly the
   * same set of records as in the current ES filter, the proxy takes
   * responsibility for the warehouse update as well.
   *
   * @param array $ids
   *   List of occurrence IDs.
   * @param int $nid
   *   Node ID for authentication.
   */
  private static function updateWarehouseVerificationAction(array $ids, $nid) {
    $data = [
      'website_id' => $_POST['website_id'],
      'user_id' => $_POST['user_id'],
      'occurrence:ids' => implode(',', $ids),
    ];
    if (!empty($_POST['occurrence_comment:comment'])) {
      $data['occurrence_comment:comment'] = $_POST['occurrence_comment:comment'];
    }
    if (!empty($_POST['occurrence:record_status'])) {
      $data['occurrence:record_decision_source'] = 'H';
      $data['occurrence:record_status'] = $_POST['occurrence:record_status'];
    }
    if (!empty($_POST['occurrence:record_substatus'])) {
      $data['occurrence:record_substatus'] = $_POST['occurrence:record_substatus'];
    }
    if (!empty($_POST['occurrence:taxa_taxon_list_id'])) {
      $data['occurrence:taxa_taxon_list_id'] = $_POST['occurrence:taxa_taxon_list_id'];
      // Switch endpoint if redetermining.
      $action = 'list_redet';
    }
    else {
      $action = 'list_verify';
    }
    $conn = iform_get_connection_details($nid);
    $auth = helper_base::get_read_write_auth($conn['website_id'], $conn['password']);
    $request = helper_base::$base_url . "index.php/services/data_utils/$action";
    $postargs = helper_base::array_to_query_string(array_merge($data, $auth['write_tokens']), TRUE);
    $response = helper_base::http_post($request, $postargs);
    if ($response['output'] !== 'OK') {
      throw new Exception($response['output']);
    }
  }

  /**
   * Retrieves the required HTTP headers for an Elasticsearch request.
   *
   * Header sets content type to application/json and adds an Authorization
   * header appropriate to the method.
   *
   * @param array $config
   *   Elasticsearch configuration.
   * @param string $contentType
   *   Content type, defaults to application/json.
   *
   * @return array
   *   Header strings.
   */
  public static function getHttpRequestHeaders($config, $contentType = 'application/json') {
    $headers = [
      "Content-Type: $contentType",
    ];
    if (empty($config['es']['auth_method']) || $config['es']['auth_method'] === 'directClient') {
      $headers[] = 'Authorization: USER:' . $config['es']['user'] . ':SECRET:' . $config['es']['secret'];
    }
    elseif ($config['es']['auth_method'] === 'directWebsite') {
      iform_load_helpers(['helper_base']);
      $tokens = [
        'WEBSITE_ID',
        $config['indicia']['website_id'],
        'SECRET',
        $config['indicia']['password'],
      ];
      if (isset($config['es']['scope'])) {
        $tokens[] = 'SCOPE';
        $tokens[] = $config['es']['scope'];
        $userId = hostsite_get_user_field('indicia_user_id');
        if ($userId) {
          $tokens[] = 'USER_ID';
          $tokens[] = $userId;
        }
      }
      $headers[] = 'Authorization: ' . implode(':', $tokens);
    }
    else {
      $keyFile = \Drupal::service('file_system')->realpath("private://") . '/private.key';
      if (!file_exists($keyFile)) {
        // Fall back on legacy setup.
        $keyFile = \Drupal::service('file_system')->realpath("private://") . '/rsa_private.pem';
      }
      if (!file_exists($keyFile)) {
        hostsite_log('error', 'Missing private key file for jwtUser Elasticsearch authentication.');
        throw new ElasticsearchProxyAbort('Method not allowed as server configuration incomplete', 405);
      }
      $privateKey = file_get_contents($keyFile);
      $payload = [
        'iss' => rtrim(hostsite_get_url('<front>', [], FALSE, TRUE), '/'),
        'http://indicia.org.uk/user:id' => hostsite_get_user_field('indicia_user_id'),
        'scope' => $config['es']['scope'],
        'exp' => time() + 300,
      ];
      $modulePath = \Drupal::service('module_handler')->getModule('iform')->getPath();
      // @todo persist the token in the cache?
      require_once "$modulePath/lib/php-jwt/vendor/autoload.php";
      $token = JWT::encode($payload, $privateKey, 'RS256');
      $headers[] = "Authorization: Bearer $token";
    }
    return $headers;
  }

  /**
   * A simple wrapper for the cUrl functionality to POST to Elastic.
   *
   * @param string $url
   *   Warehouse REST API Elasticsearch endpoint URL.
   * @param array $data
   *   ES request object. Can contain a property `proxyCacheTimeout` if the
   *   response should be cached for a number of seconds.
   * @param array $getParams
   *   Optional query string parameters to add to the URL, e.g. _source.
   * @param bool $multipart
   *   Set to TRUE if doing a multi-part form submission.
   */
  public static function curlPost($url, array $data, array $getParams = [], $multipart = FALSE) {
    $curlResponse = FALSE;
    $cacheTimeout = FALSE;
    if (!empty($data['proxyCacheTimeout'])) {
      $cacheKey = [
        'post' => json_encode($data),
        'get' => json_encode($getParams),
      ];
      $curlResponse = helper_base::cacheGet($cacheKey);
      if ($curlResponse) {
        $curlResponse = json_decode($curlResponse, TRUE);
      }
      else {
        $cacheTimeout = $data['proxyCacheTimeout'];
      }
      unset($data['proxyCacheTimeout']);
    }
    if (!$curlResponse) {
      $allowedGetParams = ['filter_path'];
      // Additional GET params should only be used if valid for ES.
      foreach ($allowedGetParams as $param) {
        if (!empty($_GET[$param])) {
          $getParams[$param] = $_GET[$param];
        }
      }
      if (count($getParams)) {
        $url .= '?' . http_build_query($getParams);
      }
      $session = curl_init($url);
      curl_setopt($session, CURLOPT_POST, 1);
      curl_setopt($session, CURLOPT_POSTFIELDS, $multipart ? $data : json_encode($data));
      curl_setopt($session, CURLOPT_HTTPHEADER, self::getHttpRequestHeaders(self::$config, $multipart ? 'multipart/form-data' : 'application/json'));
      curl_setopt($session, CURLOPT_REFERER, $_SERVER['HTTP_HOST']);
      curl_setopt($session, CURLOPT_HEADER, FALSE);
      curl_setopt($session, CURLOPT_RETURNTRANSFER, TRUE);
      // Do the POST and then close the session.
      $response = curl_exec($session);
      $curlResponse = [
        'output' => $response,
        'headers' => curl_getinfo($session),
        'httpCode' => curl_getinfo($session, CURLINFO_HTTP_CODE),
        'curlErrno' => curl_errno($session),
        'curlError' => curl_error($session),
      ];
      curl_close($session);
    }
    // Check for an error, or check if the http response was not OK.
    if ($curlResponse['httpCode'] != 200 || !empty($curlResponse['curlErrno'])) {
      throw new \IForm\WarehouseRequestException(
        $curlResponse['httpCode'],
        $curlResponse['curlErrno'] ?? 0,
        $curlResponse['curlError'] ?? '',
        $curlResponse['output'] === FALSE ? '' : $curlResponse['output'],
      );
    }
    elseif ($cacheTimeout) {
      helper_base::array_to_query_string($cacheKey);
      helper_base::cacheSet($cacheKey, json_encode($curlResponse), $cacheTimeout);
    }
    return $curlResponse['output'];
  }

  /**
   * Confirm that a permissions filter in the request is allowed for the user.
   *
   * For example, permissions may be different for accessing my vs all records
   * so this method checks against the Drupal permissions defined on the edit
   * tab, ensuring calls to the proxy can't be easily hacked.
   *
   * @param array $post
   *   Section of the $_POST data which holds the filter info.
   * @param array $readAuth
   *   Read authentication tokens.
   * @param int $nid
   *   Node ID to load configuration from.
   */
  private static function checkPermissionsFilter(array $post, array $readAuth, $nid) {
    $permissionsFilter = empty($post['permissions_filter']) ? 'p-all' : $post['permissions_filter'];
    $roleBasedPermissionsFilters = [
      'p-all',
      'p-my',
      'p-location_collation',
    ];
    $permissionName = substr($permissionsFilter, 2) . '_records_permission';
    if (in_array($permissionsFilter, $roleBasedPermissionsFilters)) {
      if (!hostsite_user_has_permission(self::$config['es'][$permissionName])) {
        throw new ElasticsearchProxyAbort("User does not have permission to $permissionName", 401);
      }
    }
    else {
      $options = ['readAuth' => $readAuth];
      iform_load_helpers(['ElasticsearchReportHelper']);
      if ($nid) {
        // Fetch available permissions filters for node.
        $nodeParams = hostsite_get_node_field_value($nid, 'params');
        if (!empty($nodeParams['structure'])) {
          $structure = helper_base::explode_lines($nodeParams['structure']);
          $state = 'search';
          foreach ($structure as $line) {
            if ($line === '[permissionFilters]') {
              $state = 'foundControl';
            }
            elseif ($state === 'foundControl') {
              if (substr($line, 0, 1) === '@') {
                $parts = explode('=', $line, 2);
                $decoded = json_decode($parts[1]);
                $options[substr($parts[0], 1)] = $decoded ?? $parts[1];
              }
              else {
                // Finish loop as done permissionFilters control options.
                break;
              }
            }
          }
        }
      }
      $availablePermissionFilters = ElasticsearchReportHelper::getPermissionFiltersOptions($options);
      // Check $permissionsFilter in list, else access denied.
      if (!array_key_exists($permissionsFilter, $availablePermissionFilters)) {
        throw new ElasticsearchProxyAbort("Unauthorised - $permissionsFilter not in " . var_export($availablePermissionFilters, TRUE), 401);
      }
    }
  }

  /**
   * Convert a posted request to an ES query.
   *
   * @param array $post
   *   Posted request data.
   */
  private static function buildEsQueryFromRequest(array $post) {
    $query = array_merge([
      'bool_queries' => [],
    ], $post);
    $bool = [
      'should' => [],
      'must_not' => [],
      'filter' => [],
    ];
    $basicQueryTypes = ['match_all', 'match_none'];
    $fieldValueQueryTypes = [
      'term',
      'match',
      'match_phrase',
      'match_phrase_prefix',
    ];
    $rangeQueryTypes = [
      'range',
    ];
    $fieldQueryTypes = [
      'exists',
    ];
    $arrayFieldQueryTypes = ['terms'];
    $stringQueryTypes = ['query_string', 'simple_query_string'];
    $objectQueryTypes = ['geo_bounding_box'];
    if (isset($query['textFilters'])) {
      // Apply any filter row parameters to the query.
      foreach ($query['textFilters'] as $field => $value) {
        // Exclamation mark reverses logic.
        $logic = substr($value, 0, 1) === '!' ? 'must_not' : 'filter';
        $value = preg_replace('/^!/', '', $value);
        $bool[$logic][] = [
          'simple_query_string' => [
            'query' => $value,
            'fields' => [$field],
            'default_operator' => 'AND',
          ],
        ];
      }
      unset($query['textFilters']);
    }
    if (isset($query['numericFilters'])) {
      // Apply any filter row parameters to the query.
      foreach ($query['numericFilters'] as $field => $value) {
        $value = str_replace(' ', '', $value);
        if (preg_match('/^(\d+(\.\d+)?)\-(\d+(\.\d+)?)$/', $value, $matches)) {
          $bool['filter'][] = [
            'range' => [
              $field => [
                'gte' => $matches[1],
                'lte' => $matches[3],
              ],
            ],
          ];
        }
        else {
          // Exclamation mark reverses logic.
          $logic = substr($value, 0, 1) === '!' ? 'must_not' : 'filter';
          $value = preg_replace('/^!/', '', $value);
          $bool[$logic][] = ['match' => [$field => $value]];
        }
      }
      unset($query['numericFilters']);
    }
    foreach ($query['bool_queries'] as $qryConfig) {
      if (!empty($qryConfig['query']) && $qryConfig['query'] !== 'null') {
        $queryDef = json_decode(
          str_replace('#value#', $qryConfig['value'], $qryConfig['query']), TRUE
        );
      }
      elseif (in_array($qryConfig['query_type'], $basicQueryTypes)) {
        $queryDef = [$qryConfig['query_type'] => new stdClass()];
      }
      elseif (in_array($qryConfig['query_type'], $fieldValueQueryTypes)) {
        // One of the standard ES field based query types (e.g. term or match).
        // Special handling needed for confidential and release_status filters.
        if ($qryConfig['field'] == 'metadata.confidential') {
          self::$confidentialFilterApplied = TRUE;
          if ($qryConfig['value'] == 'all') {
            // A special value removing any filtering on confidential.
            continue;
          }
          // Convert other values using PHP boolean rules.
          // Omit the filter and confidential = false is applied by default.
          $qryConfig['value'] = (bool) $qryConfig['value'];
        }
        elseif ($qryConfig['field'] == 'metadata.release_status') {
          // Omit the filter and release_status = 'R' is applied by default.
          self::$releaseStatusFilterApplied = TRUE;
        }
        $queryDef = [$qryConfig['query_type'] => [$qryConfig['field'] => $qryConfig['value']]];
      }
      elseif (in_array($qryConfig['query_type'], $rangeQueryTypes)) {
        $range = [
          'gte' => $qryConfig['value'][0],
          'lte' => $qryConfig['value'][1],
        ];
        $queryDef = [
          $qryConfig['query_type'] => [
            $qryConfig['field'] => $range
          ],
        ];
      }
      elseif (in_array($qryConfig['query_type'], $fieldQueryTypes)) {
        // A query type that just needs a field name.
        $queryDef = [$qryConfig['query_type'] => ['field' => $qryConfig['field']]];
      }
      elseif (in_array($qryConfig['query_type'], $arrayFieldQueryTypes)) {
        $queryDef = [$qryConfig['query_type'] => [$qryConfig['field'] => json_decode($qryConfig['value'], TRUE)]];
      }
      elseif (in_array($qryConfig['query_type'], $stringQueryTypes)) {
        // One of the ES query string based query types.
        // Sanitise special characters.
        $value = self::tidyQueryString($qryConfig['value']);

        $queryDef = [
          $qryConfig['query_type'] => [
            'query' =>  $value,
          ],
        ];
      }
      elseif (in_array($qryConfig['query_type'], $objectQueryTypes)) {
        $queryDef = [$qryConfig['query_type'] => $qryConfig['value']];
      }
      else {
        throw new ElasticsearchProxyAbort('Incorrect filter type parameter: ' . $qryConfig['query_type'], 400);
      }
      if (!empty($qryConfig['nested']) && $qryConfig['nested'] !== 'null') {
        // Must not nested queries should be handled at outer level.
        $outerBoolClause = $qryConfig['bool_clause'] === 'must_not' ? 'must_not' : 'filter';
        $innerBoolClause = $qryConfig['bool_clause'] === 'must_not' ? 'filter' : $qryConfig['bool_clause'];
        $bool[$outerBoolClause][] = [
          'nested' => [
            'path' => $qryConfig['nested'],
            'query' => [
              'bool' => [
                $innerBoolClause => [$queryDef],
              ],
            ],
          ],
        ];
      }
      else {
        $bool[$qryConfig['bool_clause']][] = $queryDef;
      }
    }
    unset($query['bool_queries']);
    // Apply a training mode filter.
    $bool['filter'][] = [
      'term' => ['metadata.trial' => hostsite_get_user_field('training') ? TRUE : FALSE],
    ];
    iform_load_helpers([]);
    $readAuth = helper_base::get_read_auth(self::$config['indicia']['website_id'], self::$config['indicia']['password']);
    if (!empty($query['permissions_filter'])) {
      self::applyPermissionsFilter($readAuth, $query, $bool);
    }
    if (!empty($query['group_filter'])) {
      self::applyGroupFilter($readAuth, $query['group_filter'], $bool, $query);
    }
    if (!empty($query['user_filters'])) {
      self::applyUserFilters($readAuth, $query, $bool);
    }

    if (!empty($query['filter_def'])) {
      self::applyFilterDef($readAuth, $query['filter_def'], $bool);
    }
    // Apply default restrictions.
    if (!self::$confidentialFilterApplied) {
      // Unless explicitly specified in a filter, hide confidential.
      $bool['filter'][] = ['term' => ['metadata.confidential' => FALSE]];
    }
    if (!self::$releaseStatusFilterApplied) {
      // Unless explicitly specified in a filter, limit to released.
      $bool['filter'][] = ['term' => ['metadata.release_status' => 'R']];
    }
    unset($query['user_filters']);
    unset($query['refresh_user_filters']);
    unset($query['permissions_filter']);
    unset($query['filter_def']);
    unset($query['group_filter']);

    $bool = array_filter($bool, function ($k) {
      return count($k) > 0;
    });
    if (!empty($bool)) {
      $query['query'] = ['bool' => $bool];
    }
    return $query;
  }

  /**
   * Check request data, including JSON-encoded values, for top_hits.
   *
   * A raw_search request is not filtered to a user's normal permissions, so
   * only supports aggregations. Prevent top_hits from cheating this and
   * bypassing the intended restrictions.
   *
   * @param mixed $value
   *   Request data to inspect.
   *
   * @return bool
   *   TRUE if a top_hits aggregation is present.
   */
  private static function containsTopHitsAggregation($value) {
    if (is_array($value)) {
      foreach ($value as $key => $item) {
        if ($key === 'top_hits' || self::containsTopHitsAggregation($item)) {
          return TRUE;
        }
      }
    }
    elseif (is_string($value)) {
      $decoded = json_decode($value, TRUE);
      if (json_last_error() === JSON_ERROR_NONE && self::containsTopHitsAggregation($decoded)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Tidying for Elasticsearch query strings.
   *
   * Prevents errors due to special characters etc.
   *
   * @param string $value
   *   Search phrase.
   *
   * @return string
   *   Escaped search phrase.
   */
  private static function tidyQueryString($value) {
    $strippedCharacters = '';
    // Strip unpaired double quotes.
    $stripQuotes = substr_count($value, '"') % 2 !== 0;
    if ($stripQuotes) {
      $strippedCharacters .= '"';
    }
    // Check grouping depth, ignoring escaped characters and quoted literals.
    $depth = 0;
    $quoted = FALSE;
    $length = strlen($value);
    for ($i = 0; $i < $length; $i++) {
      $character = $value[$i];
      if ($character === '\\') {
        $i++;
      }
      elseif ($character === '"' && !$stripQuotes) {
        $quoted = !$quoted;
      }
      elseif (!$quoted) {
        if ($character === '(') {
          $depth++;
        }
        elseif ($character === ')') {
          $depth--;
          if ($depth < 0) {
            break;
          }
        }
      }
    }
    if ($depth !== 0) {
      $strippedCharacters .= '\(\)';
    }
    // Strip []{} unless only use is field:[x TO y] (square bracket or curly
    // brace both usable in range definitions).
    preg_match_all('/[\[\{][^\]\}]*?\s+TO\s+[^\]\}]*?[\]\}]/', $value, $rangeMatches);
    preg_match_all('/[\[\{]/', $value, $leftBracketMatches);
    preg_match_all('/[\]\}]/', $value, $rightBracketMatches);
    if (count($leftBracketMatches[0]) > 0
        && ((count($rangeMatches[0]) !== count($leftBracketMatches[0]))
        || (count($rangeMatches[0]) !== count($rightBracketMatches[0])))) {
      $strippedCharacters .= '\[\]\{\}';
    }
    // Strip any reserved characters.
    if ($strippedCharacters) {
      $value = preg_replace('/[' . $strippedCharacters . ']/', '', $value);
    }
    return $value;
  }

  /**
   * Applies an option from the [permissionFilters] control.
   *
   * Converts the option to a user ID filter, geo filter, group filter, or
   * applies the selected filter ID.
   *
   * @param array $readAuth
   *   Read authorisation tokens.
   * @param array $query
   *   Request query object. May be updated, e.g. to append a user filter ID.
   * @param array $bool
   *   Constructed bool query for Elasticsearch.
   */
  private static function applyPermissionsFilter(array $readAuth, array &$query, array &$bool) {
    switch ($query['permissions_filter']) {
      case 'p-all':
        // No filter.
        break;

      case 'p-my':
        $bool['filter'][] = [
          'term' => ['metadata.created_by_id' => hostsite_get_user_field('indicia_user_id')],
        ];
        self::$config['es']['scope'] = 'user';
        break;

      case 'p-location_collation':
        $bool['filter'][] = [
          'nested' => [
            'path' => 'location.higher_geography',
            'query' => [
              'term' => ['location.higher_geography.id' => hostsite_get_user_field('location_collation')],
            ],
          ],
        ];
        break;

      default:
        // Filter possible formats.
        // g-my-ID (my group records)
        // g-ID (group records)
        // f-ID (filter)
        if (preg_match('/^(?P<type>[fg])(?P<users>-(my|all))?-(?P<id>\d+)$/', $query['permissions_filter'], $matches)) {
          if ($matches['type'] === 'f') {
            // Add filter ID to list that will be applied later.
            $query['user_filters'][] = $matches['id'];
            self::$setScopeUsingFilter = $matches['id'];
          }
          elseif ($matches['type'] === 'g') {
            // Group filter, should allow reporting access.
            self::$config['es']['scope'] = 'reporting';
            self::applyGroupFilter($readAuth, [
              'id' => $matches['id'],
              'implicit' => FALSE,
            ], $bool, $query);
          }
          if (!empty($matches['users']) && $matches['users'] === '-my') {
            // If limited to my records.
            $bool['filter'][] = [
              'term' => ['metadata.created_by_id' => hostsite_get_user_field('indicia_user_id')],
            ];
          }
        }
        else {
          // This shouldn't happen.
          throw new ElasticsearchProxyAbort('Incorrect permissions_filter parameter: ' . $query['permissions_filter'], 400);
        }

    }
  }

  /**
   * Converts a sharing term to a scope term for the REST API.
   *
   * @param string $term
   *   Sharing term, e.g. 'Data Flow', 'My'.
   *
   * @return string
   *   Scope term, e.g. 'data_flow', 'user'.
   */
  private static function sharingTermToScope($term) {
    $scope = str_replace(' ', '_', strtolower($term));
    $scope = $scope === 'my' ? 'user' : $scope;
    return $scope;
  }

  /**
   * Converts Indicia style filters in proxy request to ES query syntax.
   *
   * @param array $readAuth
   *   Read authentication tokens.
   * @param array $query
   *   Query passed in proxy request, which may contain an array of
   *   user_filters (filter IDs) to convert.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  public static function applyUserFilters(array $readAuth, array $query, array &$bool) {
    if (count($query['user_filters']) > 0) {
      require_once 'report_helper.php';
      foreach ($query['user_filters'] as $userFilter) {
        $filterData = report_helper::get_report_data([
          'dataSource' => '/library/filters/filter_with_transformed_searcharea',
          'extraParams' => [
            'filter_id' => $userFilter,
          ],
          'readAuth' => $readAuth,
          'caching' => $query['refresh_user_filters'] === 'true' ? 'store' : TRUE,
        ]);
        if (count($filterData) === 0) {
          throw new Exception("Filter with ID $userFilter could not be loaded.");
        }
        $definition = json_decode($filterData[0]['definition'], TRUE);
        // Can't be both searchArea (freehand) and location area.
        $definition['searchArea'] = $filterData[0]['search_area']
          ? $filterData[0]['search_area'] : $filterData[0]['location_area'];
        self::applyFilterDef($readAuth, $definition, $bool);
        if ($userFilter == self::$setScopeUsingFilter) {
          self::$config['es']['scope'] = self::sharingTermToScope($filterData[0]['sharing']);
        }
      }
    }
  }

  /**
   * For group filter where implicit=true, apply a members filter.
   *
   * @param array $readAuth
   *   Read authentication tokens.
   * @param array $groupIds
   *   IDs of groups to fetch members for, can be multiple.
   * @param array $bool
   *   Query bool clauses to add the filter to.
   */
  private static function applyGroupMembersFilter(array $readAuth, array $groupIds, array &$bool) {
    $groupUsersData = helper_base::get_population_data([
      'table' => 'groups_user',
      'extraParams' => $readAuth + [
        'query' => json_encode(['in' => ['group_id' => $groupIds]]),
        'columns' => 'user_id',
      ],
      'cachePerUser' => FALSE,
    ]);
    $userIds = [];
    foreach ($groupUsersData as $user) {
      $userIds[] = (integer) $user['user_id'];
    }
    $bool['filter'][] = [
      'terms' => ['metadata.created_by_id' => $userIds],
    ];
  }

  /**
   * Applies a group's filter to the request.
   */
  private static function applyGroupFilter(array $readAuth, $groupFilter, array &$bool, &$query) {
    /*
     * Modes
     * - match group ID + match filter (implicit=f)
     * - match group members + match filter (implicit=t)
     * - match filter only (implicit=null)
     * Bool implicit value may be read from URL, or code, so need to be
     * flexible.
     */
    // Filtering needs to be aware of contained/container groups.
    $groupIdsIncludingChildren = [$groupFilter['id']];
    $groupIdsIncludingParent = [$groupFilter['id']];
    if (IndiciaConversions::toBool($groupFilter['implicit']) !== NULL && IndiciaConversions::toBool($groupFilter['container'] ?? NULL)) {
      // If a container group, then add the child groups to the list we will
      // filter using.
      $containedGroups = helper_base::get_population_data([
        'table' => 'group',
        'extraParams' => $readAuth + [
          'contained_by_group_id' => $groupFilter['id'],
          'columns' => 'id',
        ],
        'cachePerUser' => FALSE,
      ]);
      foreach ($containedGroups as $g) {
        $groupIdsIncludingChildren[] = $g['id'];
      }
    }
    if (!empty($groupFilter['contained_by_group_id'])) {
      // If a contained group, add the parent group ID.
      $groupIdsIncludingParent[] = $groupFilter['contained_by_group_id'];
    }
    if (IndiciaConversions::toBool($groupFilter['implicit']) === FALSE) {
      // Include only records added to group linked form (with group_id set),
      // including contained groups.
      $bool['filter'][] = [
        'terms' => ['metadata.group.id' => $groupIdsIncludingChildren],
      ];
    }
    elseif (IndiciaConversions::toBool($groupFilter['implicit']) === TRUE) {
      // Records added by group members, including contained groups.
      self::applyGroupMembersFilter($readAuth, $groupIdsIncludingChildren, $bool);
    }
    // Apply the filter, including the container group filter.
    $groupData = helper_base::get_population_data([
      'table' => 'group',
      'extraParams' => $readAuth + [
        'query' => json_encode([
          'in' => [
            'id' => $groupIdsIncludingParent,
          ],
        ]),
      ],
      'cachePerUser' => FALSE,
    ]);
    if (count($groupData) === 0) {
      throw new Exception("Group $groupFilter[id] not found");
    }
    // Load the filter into user filters, so it gets applied with the rest.
    foreach ($groupData as $g) {
      if (!empty($g['filter_id'])) {
        $query['user_filters'][] = $g['filter_id'];
      }
    }
  }

  /**
   * Converts from an old style PG filter def to ES bool query.
   *
   * @param array $readAuth
   *   Read authentication tokens.
   * @param array $definition
   *   PG filter definition.
   * @param array $bool
   *   ES bool query definition which will be updated with the ES bool query.
   */
  public static function applyFilterDef(array $readAuth, array $definition, array &$bool) {
    self::convertLocationListToSearchArea($definition, $readAuth);
    self::applyUserFiltersTaxonGroupList($definition, $bool);
    self::applyUserFiltersTaxaTaxonList($definition, $bool, $readAuth);
    self::applyUserFiltersTaxonMeaning($definition, $bool, $readAuth);
    self::applyUserFiltersTaxaTaxonListExternalKey($definition, $bool);
    self::applyUserFiltersTaxonRankSortOrder($definition, $bool);
    self::applyFlagFilter('marine', $definition, $bool);
    self::applyFlagFilter('freshwater', $definition, $bool);
    self::applyFlagFilter('terrestrial', $definition, $bool);
    self::applyFlagFilter('non_native', $definition, $bool);
    self::applyUserFiltersSearchArea($definition, $bool);
    self::applyUserFiltersLocationName($definition, $bool);
    self::applyUserFiltersIndexedLocationList($definition, $bool);
    self::applyUserFiltersIndexedLocationTypeList($definition, $bool, $readAuth);
    self::applyUserFiltersDate($definition, $bool);
    self::applyUserFiltersWho($definition, $bool);
    self::applyUserFiltersOccId($definition, $bool);
    self::applyUserFiltersOccExternalKey($definition, $bool);
    self::applyUserFiltersSmpId($definition, $bool);
    self::applyUserFiltersQuality($definition, $bool);
    self::applyUserFiltersCertainty($definition, $bool);
    self::applyUserFiltersIdentificationDifficulty($definition, $bool);
    self::applyUserFiltersIdentificationClassifierAgreement($definition, $bool);
    self::applyUserFiltersRuleChecks($definition, $bool);
    self::applyUserFiltersHasPhotos($definition, $bool);
    self::applyUserFiltersDnaDerived($definition, $bool);
    self::applyUserFiltersLicences($definition, $bool, $readAuth);
    self::applyUserFiltersCoordinatePrecision($definition, $bool);
    self::applyUserFiltersWebsiteList($definition, $bool);
    self::applyUserFiltersSurveyList($definition, $bool);
    self::applyUserFiltersImportGuidList($definition, $bool);
    self::applyUserFiltersInputFormList($definition, $bool);
    self::applyUserFiltersGroupId($definition, $bool);
    self::applyUserFiltersAccessRestrictions($definition, $bool);
    self::applyUserFiltersTaxaScratchpadList($definition, $bool, $readAuth);
  }

  /**
   * If there is a location_list in the filter, convert to searchArea.
   *
   * This requires fetching the combined boundaries from the warehouse,
   * transformed to EPSG:4326.
   */
  private static function convertLocationListToSearchArea(array &$definition, array $readAuth) {
    $filter = self::getDefinitionFilter($definition, [
      'location_list',
      'location_id',
    ]);
    if (!empty($filter)) {
      if (defined('KOHANA')) {
        // Use direct access as on warehouse.
        $polygon = warehouseEsFilters::getCombinedBoundaryData($filter['value']);
      }
      else {
        // API access as on client.
        require_once 'report_helper.php';
        $boundaryData = report_helper::get_report_data([
          'dataSource' => '/library/locations/locations_combined_boundary_transformed',
          'extraParams' => [
            'location_ids' => $filter['value'],
          ],
          'readAuth' => $readAuth,
          'caching' => TRUE,
          'cachePerUser' => FALSE,
        ]);
        $polygon = $boundaryData[0]['geom'];
      }
      $definition['searchArea'] = $polygon;
    }
  }

  /**
   * Converts an Indicia filter definition taxon_group_list to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersTaxonGroupList(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, [
      'taxon_group_list',
      'taxon_group_id',
    ]);
    if (!empty($filter)) {
      $bool['filter'][] = [
        'terms' => ['taxon.group_id' => explode(',', $filter['value'])],
      ];
    }
  }

  /**
   * Generic function to apply a taxonomy filter to ES query.
   *
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   * @param array $readAuth
   *   Read authentication tokens.
   * @param string $filterField
   *   Name of the field to filter on ('id' or 'taxon_meaning_id').
   * @param string $filterValues
   *   Comma separated list of IDs to filter against.
   */
  private static function applyTaxonomyFilter(array &$bool, array $readAuth, $filterField, $filterValues) {
    // Convert the IDs to external keys, stored in ES as taxon_ids.
    if (defined('KOHANA')) {
      // Use direct access as on warehouse.
      $taxonData = warehouseEsFilters::taxonIdsToExternalKeys($filterField, $filterValues);
    }
    else {
      // API access as on client.
      $taxonData = helper_base::get_population_data([
        'report' => 'library/taxa/convert_ids_to_external_keys',
        'extraParams' => [
          $filterField => $filterValues,
          'master_checklist_id' => hostsite_get_config_value('iform', 'master_checklist_id', 0),
        ] + $readAuth,
        'cachePerUser' => FALSE,
      ]);
    }
    $keys = [];
    foreach ($taxonData as $taxon) {
      $keys[] = $taxon['external_key'];
    }
    $keys = array_unique($keys);
    $bool['filter'][] = ['terms' => ['taxon.higher_taxon_ids' => $keys]];
  }

  /**
   * Converts an Indicia filter definition taxa_taxon_list_list to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   * @param array $readAuth
   *   Read authentication tokens.
   */
  private static function applyUserFiltersTaxaTaxonList(array $definition, array &$bool, array $readAuth) {
    $filter = self::getDefinitionFilter($definition, [
      'taxa_taxon_list_list',
      'higher_taxa_taxon_list_list',
      'taxa_taxon_list_id',
      'higher_taxa_taxon_list_id',
    ]);
    if (!empty($filter)) {
      self::applyTaxonomyFilter($bool, $readAuth, 'id', $filter['value']);
    }
  }

  /**
   * Converts an Indicia filter definition taxon_meaning_list to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   * @param array $readAuth
   *   Read authentication tokens.
   */
  private static function applyUserFiltersTaxonMeaning(array $definition, array &$bool, array $readAuth) {
    $filter = self::getDefinitionFilter($definition, [
      'taxon_meaning_list',
      'taxon_meaning_id',
    ]);
    if (!empty($filter)) {
      self::applyTaxonomyFilter($bool, $readAuth, 'taxon_meaning_id', $filter['value']);
    }
  }

  /**
   * Converts an filter def taxa_taxon_list_external_key_list to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersTaxaTaxonListExternalKey(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, [
      'taxa_taxon_list_external_key_list',
    ]);
    if (!empty($filter)) {
      $bool['filter'][] = ['terms' => ['taxon.higher_taxon_ids' => explode(',', $filter['value'])]];
    }
  }

  /**
   * Converts a filter definition taxon_rank_sort_order filter to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersTaxonRankSortOrder(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['taxon_rank_sort_order']);
    // Filter op can be =, >= or <=.
    if (!empty($filter)) {
      if ($filter['op'] === '=') {
        $bool['filter'][] = [
          'term' => [
            'taxon.taxon_rank_sort_order' => $filter['value'],
          ],
        ];
      }
      else {
        $gte = $filter['op'] === '>=' ? $filter['value'] : NULL;
        $lte = $filter['op'] === '<=' ? $filter['value'] : NULL;
        $bool['filter'][] = [
          'range' => [
            'taxon.taxon_rank_sort_order' => [
              'gte' => $gte,
              'lte' => $lte,
            ],
          ],
        ];
      }
    }
  }

  /**
   * Converts a filter definition flag filter to an ES query.
   *
   * @param string $flag
   *   Flag name, e.g. marine, terrestrial, freshwater, non_native.
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyFlagFilter($flag, array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ["{$flag}_flag"]);
    // Filter op can be =, >= or <=.
    if (!empty($filter) && $filter['value'] !== 'all') {
      $bool['filter'][] = [
        'term' => [
          "taxon.$flag" => $filter['value'] === 'Y',
        ],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition search_area to an ES query.
   *
   * For ES purposes, any location_list filter is modified to a searchArea
   * filter beforehand.
   *
   * @param array $definition
   *   Containing WKT for the searchArea in EPSG:4326.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersSearchArea($definition, array &$bool) {
    if (!empty($definition['searchArea']) || !empty($definition['bufferedSearchArea'])) {
      $bool['filter'][] = [
        'geo_shape' => [
          'location.geom' => [
            'shape' => $definition['bufferedSearchArea'] ?? $definition['searchArea'],
            'relation' => 'intersects',
          ],
        ],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition location_name to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersLocationName(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['location_name']);
    if (!empty($filter)) {
      $bool['filter'][] = ['match_phrase' => ['location.verbatim_locality' => $filter['value']]];
    }
  }

  /**
   * Converts an Indicia filter definition indexed_location_list to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersIndexedLocationList(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, [
      'indexed_location_list',
      'indexed_location_id',
    ]);
    if (!empty($filter)) {
      $boolClause = !empty($filter['op']) && $filter['op'] === 'not in' ? 'must_not' : 'filter';
      $bool[$boolClause][] = [
        'nested' => [
          'path' => 'location.higher_geography',
          'query' => [
            'terms' => ['location.higher_geography.id' => explode(',', $filter['value'])],
          ],
        ],
      ];
    }
  }

  /**
   * Converts a filter definition indexed_location_type_list to an ES query.
   *
   * Returns all records in locations of the given type(s).
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   * @param array $readAuth
   *   Read authentication tokens.
   */
  private static function applyUserFiltersIndexedLocationTypeList(array $definition, array &$bool, array $readAuth) {
    $filter = self::getDefinitionFilter($definition, ['indexed_location_type_list']);
    if (!empty($filter)) {
      // Convert the location type IDs to terms that are used in the ES
      // document.
      if (defined('KOHANA')) {
        // Use direct access as on warehouse.
        $typeTerms = warehouseEsFilters::getTermsFromIds($filter);
      }
      else {
        // API access as on client.
        $typeTerms = helper_base::get_population_data([
          'table' => 'termlists_term',
          'extraParams' => [
            'id' => $filter,
            'view' => 'cache',
          ] + $readAuth,
        ]);
      }
      $types = [];
      foreach ($typeTerms as $typeTermRow) {
        $types[] = $typeTermRow['term'];
      }
      if (count($types) > 0) {
        $bool['filter'][] = [
          'nested' => [
            'path' => 'location.higher_geography',
            'query' => [
              'terms' => ['location.higher_geography.type' => $types],
            ],
          ],
        ];
      }
    }
  }

  /**
   * Converts an Indicia filter definition date filter to an ES query.
   *
   * Date range, year or date age filters supported. Support for recorded
   * (default), input, edited, verified dates. Age is supported as long as
   * format specifies age in minutes, hours, days, weeks, months or years.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersDate(array $definition, array &$bool) {
    $esFields = [
      'recorded' => 'event.date_start',
      'input' => 'metadata.created_on',
      'edited' => 'metadata.updated_on',
      'verified' => 'identification.verified_on',
    ];
    $dateTypes = ['recorded', 'input', 'edited', 'verified'];
    foreach ($dateTypes as $dateType) {
      $prefix = $dateType === 'recorded' ? '' : "{$dateType}_";
      if (!empty($definition["{$prefix}date_year"]) && !empty($definition["{$prefix}date_year_op"])) {
        $range = [];
        if ($definition["{$prefix}date_year_op"] === '=' || $definition["{$prefix}date_year_op"] === '>=') {
          $range['gte'] = $definition["{$prefix}date_year"] . '-01-01';
        }
        if ($definition["{$prefix}date_year_op"] === '=' || $definition["{$prefix}date_year_op"] === '<=') {
          $range['lte'] = $definition["{$prefix}date_year"] . '-12-31';
        }
        if (count($range) > 0) {
          $bool['filter'][] = [
            'range' => [
              $esFields[$dateType] => $range,
            ],
          ];
        }
      }
      else {
        // Check for other filters that work off the precise date fields.
        $dateOperations = [
          'from' => 'gte',
          'to' => 'lte',
          'age' => 'gte',
        ];
        foreach ($dateOperations as $fieldSuffix => $esOp) {
          $fieldName = "{$prefix}date_{$fieldSuffix}";
          if (!empty($definition[$fieldName])) {
            $value = $definition[$fieldName];
            // Convert date format.
            if (preg_match('/^(?P<d>\d{2})\/(?P<m>\d{2})\/(?P<Y>\d{4})$/', $value, $matches)) {
              $value = "$matches[Y]-$matches[m]-$matches[d]";
            }
            elseif ($fieldSuffix === 'age') {
              $value = 'now-' . str_replace(
                ['minute', 'hour', 'day', 'week', 'month', 'year', 's', ' '],
                ['m', 'H', 'd', 'w', 'M', 'y', '', ''],
                strtolower($value)
              );
            }
            $bool['filter'][] = [
              'range' => [
                $esFields[$dateType] => [
                  $esOp => $value,
                ],
              ],
            ];
          }
        }
      }
    }
  }

  /**
   * Converts an Indicia filter definition my_records filter to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersWho(array $definition, array &$bool) {
    if (isset($definition['my_records']) && ((string) $definition['my_records'] === '1' || (string) $definition['my_records'] === '0')) {
      $bool[$definition['my_records'] === '1' ? 'filter' : 'must_not'][] = [
        'term' => ['metadata.created_by_id' => hostsite_get_user_field('indicia_user_id')],
      ];
    }
    if (!empty($definition['recorder_name']) && !empty(trim($definition['recorder_name']))) {
      $bool['filter'][] = [
        'query_string' => [
          'default_field' => 'event.recorded_by',
          'query' => '*' . $definition['recorder_name'] . '*',
        ],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition idlist or occ_id to an ES query.
   *
   * Both occ_id and idlist are filters on occurrence.id so we treat them the
   * same here.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersOccId(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['idlist', 'occ_id']);
    if (!empty($filter)) {
      $op = empty($filter['op']) ? '=' : $filter['op'];
      if ($op === '=') {
        $bool['filter'][] = [
          'terms' => ['id' => explode(',', $filter['value'])],
        ];
      }
      else {
        $translate = ['>=' => 'gte', '<=' => 'lte'];
        $bool['filter'][] = [
          'range' => [
            'id' => [
              $translate[$op] => $filter['value'],
            ],
          ],
        ];
      }
    }
  }

  /**
   * Converts an Indicia filter definition smp_id to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersSmpId(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['smp_id']);
    if (!empty($filter)) {
      $op = empty($filter['op']) ? '=' : $filter['op'];
      if ($op === '=') {
        $bool['filter'][] = [
          'terms' => ['event.event_id' => explode(',', $filter['value'])],
        ];
      }
      else {
        $translate = ['>=' => 'gte', '<=' => 'lte'];
        $bool['filter'][] = [
          'range' => [
            'event.event_id' => [
              $translate[$op] => $filter['value'],
            ],
          ],
        ];
      }
    }
  }

  /**
   * Converts an filter definition occurrence_external_key to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersOccExternalKey(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['occurrence_external_key']);
    if (!empty($filter)) {
      $bool['filter'][] = [
        'terms' => ['occurrence.source_system_key' => explode(',', $filter['value'])],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition quality filter to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersQuality(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['quality']);
    if (!empty($filter)) {
      $valueList = explode(',', $filter['value']);
      $defs = [];
      foreach ($valueList as $value) {
        switch ($value) {
          // Answered query.
          case 'A':
            $defs[] = [
              'term' => ['identification.query.keyword' => 'A'],
            ];
            break;

          // Plausible.
          case 'C3':
            $defs[] = [
              'bool' => [
                'filter' => [
                  ['term' => ['identification.verification_status' => 'C']],
                  ['term' => ['identification.verification_substatus' => 3]],
                ],
              ],
            ];
            break;

          // Queried.
          case 'D':
            $defs[] = [
              'term' => ['identification.query.keyword' => 'Q'],
            ];
            break;

          // Decision by other verifiers.
          case 'OV':
            $userId = hostsite_get_user_field('indicia_user_id');
            $defs[] = [
              'query_string' => ['query' => "(NOT identification.verifier.id:$userId AND _exists_:identification.verifier.id)"],
            ];
            break;

          case 'P':
            $defs[] = [
              'bool' => [
                'filter' => [
                  ['term' => ['identification.verification_status' => 'C']],
                  ['term' => ['identification.verification_substatus' => 0]],
                ],
                'must_not' => [
                  ['exists' => ['field' => 'identification.query']],
                ],
              ],
            ];
            break;

          // Not accepted.
          case 'R':
            $defs[] = [
              'term' => ['identification.verification_status' => 'R'],
            ];
            break;

          case 'R4':
            $defs[] = [
              'bool' => [
                'filter' => [
                  ['term' => ['identification.verification_status' => 'R']],
                  ['term' => ['identification.verification_substatus' => 4]],
                ],
              ],
            ];
            break;

          case 'R5':
            $defs[] = [
              'bool' => [
                'filter' => [
                  ['term' => ['identification.verification_status' => 'R']],
                  ['term' => ['identification.verification_substatus' => 5]],
                ],
              ],
            ];
            break;

          // Accepted.
          case 'V':
            $defs[] = ['term' => ['identification.verification_status' => 'V']];
            break;

          case 'V1':
            $defs[] = [
              'bool' => [
                'filter' => [
                  ['term' => ['identification.verification_status' => 'V']],
                  ['term' => ['identification.verification_substatus' => 1]],
                ],
              ],
            ];
            break;

          case 'V2':
            $defs[] = [
              'bool' => [
                'filter' => [
                  ['term' => ['identification.verification_status' => 'V']],
                  ['term' => ['identification.verification_substatus' => 2]],
                ],
              ],
            ];
            break;

          // Legacy parameters to support old filters.
          // Accepted or plausible.
          case '-3':
            $defs[] = [
              'bool' => [
                'should' => [
                  // Verified.
                  ['term' => ['identification.verification_status' => 'V']],
                  // Or plausible.
                  [
                    'bool' => [
                      'filter' => [
                        ['term' => ['identification.verification_status' => 'C']],
                        ['term' => ['identification.verification_substatus' => 3]],
                      ],
                    ],
                  ],
                ],
              ],
            ];
            break;

          // Not queried or rejected.
          case '!D':
            $defs[] = [
              'bool' => [
                'must_not' => [
                  ['term' => ['identification.verification_status' => 'R']],
                  ['terms' => ['identification.query.keyword' => ['Q', 'A']]],
                ],
              ],
            ];
            break;

          // Not rejected.
          case '!R':
            $defs[] = [
              'bool' => [
                'must_not' => [
                  ['term' => ['identification.verification_status' => 'R']],
                ],
              ],
            ];
            break;

          // Recorder certain.
          case 'C':
            $defs[] = [
              'bool' => [
                'filter' => [
                  ['term' => ['identification.recorder_certainty.keyword' => 'Certain']],
                ],
                'must_not' => [
                  ['term' => ['identification.verification_status' => 'R']],
                ],
              ],
            ];
            break;

          // Queried or not accepted.
          case 'DR':
            $defs[] = [
              'bool' => [
                'should' => [
                  ['term' => ['identification.verification_status' => 'R']],
                  ['match' => ['identification.query' => 'Q']],
                ],
              ],
            ];
            break;

          // Recorder thinks record identification is likely.
          case 'L':
            $defs[] = [
              'bool' => [
                'filter' => [
                  [
                    'terms' => [
                      'identification.recorder_certainty.keyword' => [
                        'Certain',
                        'Likely',
                      ],
                    ],
                  ],
                ],
                'must_not' => [
                  ['term' => ['identification.verification_status' => 'R']],
                ],
              ],
            ];
            break;

          default:
            // Nothing to do for 'all'.
        }
      }
      if (!empty($defs)) {
        $boolGroup = !empty($filter['op']) && $filter['op'] === 'not in' ? 'must_not' : 'filter';
        if (count($defs) === 1) {
          // Single filter can be simplified.
          $bool[$boolGroup][] = [array_keys($defs[0])[0] => array_values($defs[0])[0]];
        }
        else {
          // Join multiple filters with OR.
          $bool[$boolGroup][] = ['bool' => ['should' => $defs]];
        }
      }
    }
  }

  /**
   * Converts an Indicia filter definition certainty filter to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersCertainty(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['certainty']);
    if (!empty($filter)) {
      $certaintyCodes = explode(',', $filter['value']);
      $certaintyMapping = [
        'C' => 'Certain',
        'L' => 'Likely',
        'U' => 'Maybe',
      ];
      $certaintyTerms = [];
      foreach ($certaintyCodes as $code) {
        if (array_key_exists($code, $certaintyMapping)) {
          $certaintyTerms[] = $certaintyMapping[$code];
        }
      }
      $boolClauses = [];
      if (in_array('NS', $certaintyCodes)) {
        // Not stated in the list, needs special handling.
        $boolClauses['must_not'] = ['exists' => ['field' => 'identification.recorder_certainty']];
      }
      if (count($certaintyTerms)) {
        $boolClauses['filter'] = ['terms' => ['identification.recorder_certainty.keyword' => $certaintyTerms]];
      }
      if (count($boolClauses) === 1) {
        $bool[array_keys($boolClauses)[0]][] = array_values($boolClauses)[0];
      }
      elseif (count($boolClauses) === 2) {
        $bool['filter'][] = [
          'bool' => [
            'should' => [
              [
                'bool' => [
                  array_keys($boolClauses)[0] => [
                    array_values($boolClauses)[0],
                  ],
                ],
              ],
              [
                'bool' => [
                  array_keys($boolClauses)[1] => [
                    array_values($boolClauses)[1],
                  ],
                ],
              ],
            ],
          ],
        ];
      }
    }
  }

  /**
   * Converts an Indicia filter id difficulty filter to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersIdentificationDifficulty(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['identification_difficulty']);
    if (!empty($filter) && !empty($filter['op'])) {
      if (in_array($filter['op'], ['>=', '<='])) {
        $test = $filter['op'] === '>=' ? 'gte' : 'lte';
        $bool['filter'][] = [
          'range' => [
            'identification.auto_checks.identification_difficulty' => [
              $test => $filter['value'],
            ],
          ],
        ];
      }
      else {
        $bool['filter'][] = ['term' => ['identification.auto_checks.identification_difficulty' => $filter['value']]];
      }
    }
  }

  /**
   * Converts classifier_agreement filter to an ES filter.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersIdentificationClassifierAgreement(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['classifier_agreement']);
    if (!empty($filter)) {
      switch (strtolower($filter['value'])) {
        case 'y':
          // Any record where a classifier used and agrees with the det.
          $chosenFilter = TRUE;
          break;

        case 'n':
          // Any record where a classifier used and disagrees with the det.
          $chosenFilter = FALSE;
          break;

        case 'c':
          // Any record where a classifier used.
          $bool['filter'][] = [
            'exists' => [
              'field' => 'identification.classifier',
            ],
          ];
          return;

        default:
          // Filter not recognised so ignored.
          return;
      }
      $bool['filter'][] = [
        'term' => [
          'identification.classifier.current_determination.classifier_chosen' => $chosenFilter,
        ],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition rule checks filter to an ES query.
   *
   * Handles both automatic checks and a user's custom verification rule flags.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersRuleChecks(array $definition, array &$bool) {
    // Also check for legacy autocheck_rule filters which are now merged with
    // autochecks.
    $filter = self::getDefinitionFilter($definition, [
      'autocheck_rule',
      'autochecks',
    ]);
    if (!empty($filter)) {
      if (in_array($filter['value'], ['P', 'F'])) {
        // Pass or Fail options are auto-checks from the Data Cleaner module.
        $bool['filter'][] = [
          'match' => [
            'identification.auto_checks.result' => $filter['value'] === 'P',
          ],
        ];
        if ($filter['value'] === 'P') {
          $bool['filter'][] = [
            'query_string' => ['query' => '_exists_:identification.auto_checks.verification_rule_types_applied'],
          ];
        }
      }
      elseif (in_array($filter['value'], ['PC', 'FC'])) {
        // Pass Custom or Fail Custom options are for custom verification rule
        // checks.
        $test = $filter['value'] === 'PC' ? 'must_not' : 'filter';
        $bool[$test][] = [
          'nested' => [
            'path' => 'identification.custom_verification_rule_flags',
            'query' => [
              'term' => [
                'identification.custom_verification_rule_flags.created_by_id' => hostsite_get_user_field('indicia_user_id'),
              ],
            ],
          ],
        ];
      }
      else {
        // Other filter values are rule names.
        $value = str_replace('_', '', $filter['value']);
        // Map to an alternative version in case the Record Cleaner API being used.
        $rcValue = self::mapIndiciaRuleTypeToRecordCleaner($value);
        $bool['filter'][] = [
          'terms' => ['identification.auto_checks.output.rule_type' => [$value,  $rcValue]],
        ];
      }
    }
  }

  /**
   * Maps Indicia rule types to Record Cleaner rule types.
   *
   * For use in ES rule filters.
   *
   * @param string $indiciaRuleType
   *   The Indicia rule type.
   *
   * @return string
   *   The corresponding Record Cleaner rule type.
   */
  private static function mapIndiciaRuleTypeToRecordCleaner($indiciaRuleType) {
    // Mappings should be lowercase for ES query to work.
    $mapping = [
      'period' => 'recordcleanerperiod',
      'periodwithinyear' => 'recordcleanerphenology',
      'identificationdifficulty' => 'recordcleanerdifficulty',
      'withoutpolygon' => 'recordcleanertenkm',
    ];

    return $mapping[$indiciaRuleType] ?? $indiciaRuleType;
  }

  /**
   * Converts an Indicia filter definition website_list to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersWebsiteList(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, [
      'website_list',
      'website_id',
    ]);
    if (!empty($filter)) {
      $boolClause = !empty($filter['op']) && $filter['op'] === 'not in' ? 'must_not' : 'filter';
      $bool[$boolClause][] = [
        'terms' => ['metadata.website.id' => explode(',', $filter['value'])],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition survey_list to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersSurveyList(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, [
      'survey_list',
      'survey_id',
    ]);
    if (!empty($filter)) {
      $boolClause = !empty($filter['op']) && $filter['op'] === 'not in' ? 'must_not' : 'filter';
      $bool[$boolClause][] = [
        'terms' => ['metadata.survey.id' => explode(',', $filter['value'])],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition import_guid_list to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersImportGuidList(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['import_guid_list']);
    if (!empty($filter)) {
      $boolClause = !empty($filter['op']) && $filter['op'] === 'not in' ? 'must_not' : 'filter';
      $bool[$boolClause][] = [
        'terms' => [
          'metadata.import_guid.keyword' => explode(',', str_replace("'", '', $filter['value'])),
        ],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition input_form_list to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersInputFormList(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['input_form_list']);
    if (!empty($filter)) {
      $boolClause = !empty($filter['op']) && $filter['op'] === 'not in' ? 'must_not' : 'filter';
      $bool[$boolClause][] = [
        'terms' => [
          'metadata.input_form' => explode(',', str_replace("'", '', $filter['value'])),
        ],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition group_id to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersGroupId(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['group_id']);
    if (!empty($filter)) {
      $bool['filter'][] = [
        'terms' => ['metadata.group.id' => explode(',', $filter['value'])],
      ];
    }
  }

  /**
   * Retrieve licence codes from the database.
   *
   * Returns a list of licence codes grouped into open and restricted licences.
   *
   * @param array $readAuth
   *   Read authenticattion tokens.
   *
   * @return array
   *   Array with open and restricted keys, each containing a child array of
   *   codes.
   */
  private static function getLicenceCodes(array $readAuth) {
    $r = [
      'open' => [],
      'restricted' => [],
    ];
    if (defined('KOHANA')) {
      // Direct access as on warehouse.
      $licences = warehouseEsFilters::getLicences();
    }
    else {
      // API access as on client.
      $licences = helper_base::get_population_data([
        'table' => 'licence',
        'extraParams' => $readAuth,
        'columns' => 'code,open',
        'cachePerUser' => FALSE,
      ]);
    }
    foreach ($licences as $licence) {
      $r[$licence['open'] === 't' ? 'open' : 'restricted'][] = $licence['code'];
    }
    return $r;
  }

  /**
   * Returns the list of licence codes that should be included in a filter.
   *
   * @param array $licenceTypes
   *   List of types that should be in the filter, options are open and
   *   restricted.
   * @param array $licenceCodes
   *   Licence codes loaded from the database.
   *
   * @return array
   *   Simple array of the licence codes that should be included in the filter.
   */
  private static function getLicencesToAllow(array $licenceTypes, array $licenceCodes) {
    $licencesToAllow = [];
    if (in_array('open', $licenceTypes)) {
      $licencesToAllow = array_merge($licencesToAllow, $licenceCodes['open']);
    }
    if (in_array('restricted', $licenceTypes)) {
      $licencesToAllow = array_merge($licencesToAllow, $licenceCodes['restricted']);
    }
    return $licencesToAllow;
  }

  /**
   * Converts an Indicia filter's licences or media_licences to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   * @param array $readAuth
   *   Read authentication tokens.
   */
  private static function applyUserFiltersLicences(array $definition, array &$bool, array $readAuth) {
    $licenceCodes = self::getLicenceCodes($readAuth);
    $filter = self::getDefinitionFilter($definition, ['licences']);
    if (!empty($filter)) {
      $licenceTypes = explode(',', $filter['value']);
      if (count(array_diff(['none', 'open', 'restricted'], $licenceTypes)) > 0) {
        // Record licences filter. Build a list of possibilities.
        $options = [];
        if (in_array('none', $licenceTypes)) {
          // Add option for records that have no licences.
          $options[] = [
            'bool' => [
              'must_not' => [
                'exists' => ['field' => 'metadata.licence_code'],
              ],
            ],
          ];
        }
        // Add options for the codes matching the requested licence types.
        if (in_array('open', $licenceTypes) || in_array('restricted', $licenceTypes)) {
          $options[] = [
            'terms' => [
              'metadata.licence_code.keyword' => self::getLicencesToAllow($licenceTypes, $licenceCodes),
            ],
          ];
        }
        $bool['filter'][] = [
          'bool' => ['should' => $options],
        ];
      }
    }
    $filter = self::getDefinitionFilter($definition, ['media_licences']);
    if (!empty($filter)) {
      $licenceTypes = explode(',', $filter['value']);
      if (count(array_diff(['none', 'open', 'restricted'], $licenceTypes)) > 0) {
        // Media licences filter. Build a list of possibilities, starting with
        // allowing records with no photos.
        $options = [
          [
            'bool' => [
              'must_not' => [
                'nested' => [
                  'path' => 'occurrence.media',
                  'query' => [
                    'exists' => ['field' => 'occurrence.media'],
                  ],
                ],
              ],
            ],
          ],
        ];
        if (in_array('none', $licenceTypes)) {
          // Add option for records with photos that have no licences.
          $options[] = [
            'bool' => [
              'must_not' => [
                'nested' => [
                  'path' => 'occurrence.media',
                  'query' => [
                    'exists' => ['field' => 'occurrence.media.licence'],
                  ],
                ],
              ],
            ],
          ];
        }
        // Add options for the codes matching the requested licence types.
        if (in_array('open', $licenceTypes) || in_array('restricted', $licenceTypes)) {
          $options[] = [
            'nested' => [
              'path' => 'occurrence.media',
              'query' => [
                'terms' => [
                  'occurrence.media.licence.keyword' => self::getLicencesToAllow($licenceTypes, $licenceCodes),
                ],
              ],
            ],
          ];
        }
        $bool['filter'][] = [
          'bool' => ['should' => $options],
        ];
      }
    }
  }

  /**
   * Converts a filter definition coordinate_precision filter to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersCoordinatePrecision(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['coordinate_precision']);
    if (!empty($filter)) {
      // Default is same as or better than.
      $filter['op'] = $filter['op'] ?? '<=';
      if ($filter['op'] === '=') {
        $bool['filter'][] = [
          'term' => ['location.coordinate_uncertainty_in_meters' => $filter['value']],
        ];
      }
      else {
        $op = $filter['op'] === '<=' ? 'lte' : 'gt';
        $bool['filter'][] = [
          'range' => [
            'location.coordinate_uncertainty_in_meters' => [
              $op => $filter['value'],
            ],
          ],
        ];
      }
    }
  }

  /**
   * Converts an Indicia filter definition has_photos filter to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersHasPhotos(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['has_photos']);
    if (!empty($filter)) {
      $boolClause = in_array($filter['value'], ['1', 't']) ? 'filter' : 'must_not';
      $bool[$boolClause][] = [
        'nested' => [
          'path' => 'occurrence.media',
          'query' => [
            'bool' => [
              'filter' => ['exists' => ['field' => 'occurrence.media']],
            ],
          ],
        ],
      ];
    }
  }

  /**
   * Converts an Indicia filter definition dna_derived filter to an ES query.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersDnaDerived(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['dna_derived']);
    if (!empty($filter)) {
      $filterValue = in_array($filter['value'], ['1', 't']) ? TRUE : FALSE;
      $bool['filter'][] = [
        'term' => ['occurrence.dna_derived' => $filterValue],
      ];
    }
  }

  /**
   * Converts an Indicia filter access restrictions to an ES query.
   *
   * Covers the following fields:
   * * confidential
   * * exclude_sensitive
   * * release_status.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   */
  private static function applyUserFiltersAccessRestrictions(array $definition, array &$bool) {
    $filter = self::getDefinitionFilter($definition, ['confidential']);
    if (!empty($filter)) {
      if ($filter['value'] !== 'all') {
        $bool['filter'][] = [
          'term' => ['metadata.confidential' => $filter['value'] === 't' ? TRUE : FALSE],
        ];
      }
      self::$confidentialFilterApplied = TRUE;
    }
    $filter = self::getDefinitionFilter($definition, ['exclude_sensitive']);
    if (!empty($filter)) {
      $bool['filter'][] = ['term' => ['metadata.sensitive' => FALSE]];
    }
    $filter = self::getDefinitionFilter($definition, ['release_status']);
    $userId = hostsite_get_user_field('indicia_user_id');
    if (!empty($filter)) {
      switch ($filter['value']) {
        case 'R':
          // Released.
          $bool['filter'][] = ['term' => ['metadata.release_status' => 'R']];
          break;

        case 'RM':
          // Released by other recorders plus my own unreleased records.
          $bool['filter'][] = [
            'query_string' => ['query' => "metadata.release_status:R OR metadata.created_by_id:$userId"],
          ];
          break;

        case 'U':
          // Unreleased because records belong of a project that has not yet
          // released the records.
          $bool['filter'][] = ['term' => ['metadata.release_status' => 'U']];
          break;

        case 'RU':
          // Released plus unreleased because records belong to a project that
          // has not yet released the records.
          $bool['must_not'][] = ['term' => ['metadata.release_status' => 'P']];
          break;

        case 'P':
          // Recorder has requested a precheck before release.
          $bool['filter'][] = ['term' => ['metadata.release_status' => 'P']];
          break;

        case 'RP':
          // Released plus records where recorder has requested a precheck
          // before release.
          $bool['must_not'][] = ['term' => ['metadata.release_status' => 'U']];
          break;

        case 'A':
          // All.
          break;

        default:
          throw new ElasticsearchProxyAbort("Invalid release_status filter value $filter[value]", 422);
      }
      self::$releaseStatusFilterApplied = TRUE;
    }
  }

  /**
   * Converts a filter definition taxa_scratchpad_list_id to an ES query.
   *
   * Finds all records for a list of taxa (using external_key as unique ID),
   * including taxonomic children.
   *
   * @param array $definition
   *   Definition loaded for the Indicia filter.
   * @param array $bool
   *   Bool clauses that filters can be added to (e.g. $bool['filter']).
   * @param array $readAuth
   *   Read authentication tokens.
   */
  private static function applyUserFiltersTaxaScratchpadList(array $definition, array &$bool, array $readAuth) {
    $filter = self::getDefinitionFilter($definition, [
      'taxa_scratchpad_list_id',
    ]);
    if (!empty($filter)) {
      if (defined('KOHANA')) {
        // Direct access as on warehouse.
        $taxonData = warehouseEsFilters::getExternalKeysForTaxonScratchpad($filter['value']);
      }
      else {
        require_once 'report_helper.php';
        // Convert the IDs to external keys, stored in ES as taxon_ids.
        $taxonData = report_helper::get_report_data([
          'dataSource' => '/library/taxa/external_keys_for_scratchpad_no_hierarchy',
          'extraParams' => [
            'scratchpad_list_id' => $filter['value'],
          ],
          'readAuth' => $readAuth,
          'caching' => TRUE,
          'cachePerUser' => FALSE,
        ]);
      }
      $keys = [];
      foreach ($taxonData as $taxon) {
        $keys[] = $taxon['external_key'];
      }
      $bool['filter'][] = ['terms' => ['taxon.higher_taxon_ids' => $keys]];
    }
  }

  /**
   * Works out the filter value and associated operation for a set of params.
   */
  private static function getDefinitionFilter($definition, array $params) {
    foreach ($params as $param) {
      if (isset($definition[$param]) && trim($definition[$param] ?? '') !== '') {
        return [
          'value' => $definition[$param],
          'op' => empty($definition[$param . '_op']) ? FALSE : $definition[$param . '_op'],
        ];
      }
    }
    return [];
  }

  /**
   * Either bulk move or edit a list of IDs.
   *
   * @return string
   *   Response from the data_utils/bulk_move or bulk_edit service.
   */
  private static function bulkProcessIds($nid, array $ids, $service, array $data) {
    // Now do the move on the warehouse.
    iform_load_helpers(['helper_base']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    $permissionFilter = [
      'permissions_filter' => $_POST['permissions_filter'] ?? 'p-all',
      'bool_queries' => [[
        'query_type' => 'terms',
        'field' => 'id',
        'value' => json_encode(array_values($ids)),
        'bool_clause' => 'filter',
      ]],
    ];
    self::checkPermissionsFilter($permissionFilter, $readAuth, $nid);
    $authorisedIds = self::getOccurrenceIdsFromFilter($nid, $permissionFilter);
    if (count($authorisedIds) !== count(array_unique($ids))) {
      throw new ElasticsearchProxyAbort('Unauthorised record ID supplied', 401);
    }
    $request = helper_base::$base_url . "index.php/services/data_utils/$service";
    $auth = helper_base::get_read_write_auth($conn['website_id'], $conn['password']);
    $postargs = helper_base::array_to_query_string(array_merge([
      'occurrence:ids' => implode(',', $ids),
    ], $data, $auth['write_tokens']), TRUE);
    $response = helper_base::http_post($request, $postargs, FALSE);
    // The response should be in JSON.
    header('Content-type: application/json');
    $output = json_decode($response['output']);
    if (!($data['precheck'] ?? 'f' === 't') && isset($output->code) && $output->code === 200) {
      // Set website ID to 0, basically disabling the ES copy of the record
      // until a proper update with correct information comes through.
      self::internalModifyListOnEs($ids, [], 0);
    }
    return $response['output'];
  }

  /**
   * Receives a list of IDs to move between websites/datasets.
   *
   * Used by the recordsMover button.
   *
   * @return string
   *   Response from the data_utils/bulk_move service.
   */
  private static function bulkMoveIds($nid, array $ids, $datasetMappings, $precheck) {
    return self::bulkProcessIds($nid, $ids, 'bulk_move', [
      'datasetMappings' => $datasetMappings,
      'precheck' => $precheck ? 't' : 'f',
    ]);
  }

  /**
   * Receives a filter defining records to move between websites/datasets.
   *
   * Used by the recordsMover button.
   */
  private static function proxyBulkMoveAll($nid) {
    $batchInfo = self::getOccurrenceIdPageFromFilter(
      $nid,
      $_POST['occurrence:idsFromElasticFilter'],
      $_POST['search_after'] ?? NULL,
    );
    if (empty($batchInfo['ids'])) {
      echo json_encode([
        'code' => 204,
        'message' => 'No Content',
      ]);
      return;
    }
    $response = self::bulkMoveIds($nid, $batchInfo['ids'], $_POST['datasetMappings'], !empty($_POST['precheck']));
    // Attach the search_after pagination info to the response.
    $responseArr = json_decode($response, TRUE);
    if (!empty($batchInfo['search_after'])) {
      // Set pagination info, but not if empty array returned (which implies
      // all done).
      $responseArr['search_after'] = $batchInfo['search_after'];
    }
    return $responseArr;
  }

  /**
   * Receives a list of IDs to move between websites/datasets.
   *
   * Used by the recordsMover button.
   */
  private static function proxyBulkMoveIds($nid) {
    return self::bulkMoveIds($nid, explode(',', $_POST['occurrence:ids']), $_POST['datasetMappings'], !empty($_POST['precheck']));
  }

  /**
   * Bulk edit a list of occurrence IDs.
   *
   * @param int $nid
   *   Node ID.
   * @param array $ids
   *   List of occurrence IDs to edit.
   * @param array $updates
   *   Key/value pairs for fields to change. Currently supports recorder_name,
   *   location_name, date and sref + sref_system.
   * @param array $options
   *   Key/value pairs for any options to pass through.
   *
   * @return array
   *   Response data containing information about affected records.
   */
  private static function bulkEditIds($nid, array $ids, array $updates, array $options) {
    $response = self::bulkProcessIds($nid, $ids, 'bulk_edit', [
      'updates' => json_encode($updates),
      'options' => json_encode(empty($options) ? new \stdClass() : $options),
    ]);
    return json_decode($response, TRUE);
  }

  /**
   * Bulk edit all records in the current filter.
   *
   * @param int $nid
   *   Node ID.
   *
   * @return array
   *   Response data containing information about affected records or next
   *   batch to fetch if paging.
   */
  private static function proxyBulkEditAll($nid) {
    $batchInfo = self::getOccurrenceIdPageFromFilter(
      $nid,
      $_POST['occurrence:idsFromElasticFilter'],
      $_POST['search_after'] ?? NULL,
    );
    if (empty($batchInfo['ids'])) {
      return [
        'code' => 204,
        'message' => 'No Content',
      ];
    }
    $response = self::bulkEditIds($nid, $batchInfo['ids'], $_POST['updates'], $_POST['options'] ?? []);
    // Attach the search_after pagination info to the response.
    if ($response['code'] === 200 && !empty($batchInfo['search_after'])) {
      // Set pagination info, but not if empty array returned (which implies
      // all done).
      $response['search_after'] = $batchInfo['search_after'];
    }
    return $response;
  }

  /**
   * Bulk edit a list of selected records.
   *
   * @param int $nid
   *   Node ID.
   *
   * @return array
   *   Response data containing information about affected records.
   */
  private static function proxyBulkEditIds($nid) {
    return self::bulkEditIds($nid, explode(',', $_POST['occurrence:ids']), $_POST['updates'], $_POST['options'] ?? []);
  }

  /**
   * Generate a list of 10 records suitable for previewing a bulk edit.
   *
   * Note that this returns the records in the dataset to be updated in order
   * of the least prevalent combinations of changing fields first. I.e. if
   * there are lots of similar records being updated, but a few are quite
   * different they should appear top of the list (as most likely to need
   * checking).
   *
   * @return array
   *   List of record data for the bulk edit preview.
   */
  private static function proxyBulkEditPreview() {
    $indiciaUserId = (int) hostsite_get_user_field('indicia_user_id', 0);
    if ($indiciaUserId <= 0) {
      throw new ElasticsearchProxyAbort('Unauthorised - an Indicia user account is required', 401);
    }
    $url = self::getEsUrl() . '/_search';
    $query = self::getBulkEditPreviewAggregateDataQuery();
    $r = self::curlPost($url, $query);
    $aggResponse = json_decode($r, TRUE);
    $allKeys = [];
    $query = self::getBulkEditPreviewRecordsDataQuery($query, $aggResponse, $allKeys);
    // Limit response for efficiency.
    $_GET['filter_path'] = implode(',', [
      'hits.hits._source.id',
      'hits.hits._source.taxon.accepted_name',
      'hits.hits._source.taxon.vernacular_name',
      'hits.hits._source.event.date_start',
      'hits.hits._source.event.date_end',
      'hits.hits._source.event.date_type',
      'hits.hits._source.event.recorded_by',
      'hits.hits._source.location.verbatim_locality',
      'hits.hits._source.location.input_sref',
      'aggregations',
    ]);
    $r = self::curlPost($url, $query);
    return self::organiseBulkEditPreview($r, $allKeys);
  }

  /**
   * Build an aggregate query for the bulk edit preview.
   *
   * @return array
   *   An Elasticsearch query definition, based on the filter defined by the
   *   request, but with data aggregated and counted by the unique field values
   *   in the fields that are going to be altered by the bulk update. This
   *   allows us to locate the field combinations that are least prevalent, as
   *   they are most likely to contain unintended records.
   */
  private static function getBulkEditPreviewAggregateDataQuery() {
    if (!empty($_POST['occurrence:idsFromElasticFilter'])) {
      $query = self::buildEsQueryFromRequest($_POST['occurrence:idsFromElasticFilter']);
    }
    elseif (!empty($_POST['occurrence:ids'])) {
      $query = [
        'query' => [
          'terms' => [
            'id' => explode(',', $_POST['occurrence:ids']),
          ],
        ],
      ];
    }
    self::ensureFilteredToCurrentUser($query);
    $termsToAggregateOn = [];
    if (!empty($_POST['updates']['recorder_name'])) {
      $termsToAggregateOn[] = ['field' => 'event.recorded_by.keyword', 'missing' => '~N/A~'];
    }
    if (!empty($_POST['updates']['date'])) {
      $termsToAggregateOn[] = ['field' => 'event.date_start'];
      $termsToAggregateOn[] = ['field' => 'event.date_end'];
      $termsToAggregateOn[] = ['field' => 'event.date_type'];
    }
    if (!empty($_POST['updates']['location_name'])) {
      $termsToAggregateOn[] = ['field' => 'location.verbatim_locality.keyword', 'missing' => '~N/A~'];
    }
    if (!empty($_POST['updates']['sref'])) {
      $termsToAggregateOn[] = ['field' => 'location.input_sref.keyword'];
    }
    $query['size'] = 0;
    if (count($termsToAggregateOn) === 1) {
      $query['aggs'] = [
        'changedfields' => [
          'terms' => array_merge([
            'order' => ['_count' => 'asc'],
            'size' => 10,
            'shard_size' => 100,
          ], $termsToAggregateOn[0]),
        ],
      ];
    }
    else {
      $query['aggs'] = [
        'changedfields' => [
          'multi_terms' => [
            'terms' => $termsToAggregateOn,
            'order' => ['_count' => 'asc'],
            'size' => 10,
            'shard_size' => 100,
          ],
        ],
      ];
    }
    return $query;
  }

  /**
   * Ensures that the query is limited to records created by the current user.
   *
   * @param array $query
   *   The Elasticsearch query array to be modified.
   */
  private static function ensureFilteredToCurrentUser(array &$query) {
    $query['query']['bool'] = $query['query']['bool'] ?? [];
    $query['query']['bool']['filter'] = $query['query']['bool']['filter'] ?? [];
    foreach ($query['query']['bool']['filter'] as &$filter) {
      if (isset($filter['term']['metadata.created_by_id']) && $filter['term']['metadata.created_by_id'] === (int) hostsite_get_user_field('indicia_user_id')) {
        // Existing filter for current user found.
        return;
      }
    }
    // Existing filter wasn't found, so enforce it.
    $query['query']['bool']['filter'][] = [
      'term' => ['metadata.created_by_id' => (int) hostsite_get_user_field('indicia_user_id')],
    ];
  }

  /**
   * Build the query for fetching the preview records.
   *
   * Uses the response from the aggregation query to find the records with the
   * combinations of values in the changing fields that are least prevalent.
   *
   * @param array $query
   *   ES query as defined for the aggregation query.
   * @param array $aggResponse
   *   Response from the aggregation query.
   * @param array $allKeys
   *   Array which will be updated to contain the aggregation key combinations
   *   included.
   *
   * @return array
   *   Elasticsearch query definition for fetching record data.
   */
  private static function getBulkEditPreviewRecordsDataQuery(array $query, array $aggResponse, array &$allKeys) {
    $queryWillFetch = 0;
    unset($query['aggs']);
    // Set a high size, as we are filtering to only fetch certain combinations
    // of fields it's unlikely to return many.
    $query['size'] = 1000;
    $allKeyQueries = [];
    $allKeys = [];
    // Add an OR section to the query so we can fetch each set of records
    // matching a bucket.
    foreach ($aggResponse['aggregations']['changedfields']['buckets'] as $bucket) {
      $boolMust = [];
      $boolMustNot = [];
      $keyIndex = 0;
      // If only a single term in the aggregation, key is a value, not an array
      // of values. Switch to array so we can treat all the same.
      if (!is_array($bucket['key'])) {
        $bucket['key'] = [$bucket['key']];
      }
      // Remember the aggregation key.
      $allKeys[] = $bucket['key'];
      // Build a filter that matches to each set of data output by the
      // aggregation query - matching on just the field values that are being
      // updated.
      if (!empty($_POST['updates']['recorder_name'])) {
        if ($bucket['key'][$keyIndex] === '~N/A~') {
          $boolMustNot[] = ['exists' => ['field' => 'event.recorded_by']];
        }
        else {
          $boolMust[] = ['term' => ['event.recorded_by.keyword' => $bucket['key'][$keyIndex]]];
        }
        $keyIndex++;
      }
      if (!empty($_POST['updates']['date'])) {
        $boolMust[] = ['term' => ['event.date_start' => $bucket['key'][$keyIndex]]];
        $boolMust[] = ['term' => ['event.date_end' => $bucket['key'][$keyIndex + 1]]];
        $boolMust[] = ['term' => ['event.date_type' => $bucket['key'][$keyIndex + 2]]];
        $keyIndex += 3;
      }
      if (!empty($_POST['updates']['location_name'])) {
        if ($bucket['key'][$keyIndex] === '~N/A~') {
          $boolMustNot[] = ['exists' => ['field' => 'location.verbatim_locality']];
        }
        else {
          $boolMust[] = ['term' => ['location.verbatim_locality.keyword' => $bucket['key'][$keyIndex]]];
        }
        $keyIndex++;
      }
      if (!empty($_POST['updates']['sref'])) {
        $boolMust[] = ['term' => ['location.input_sref.keyword' => $bucket['key'][$keyIndex]]];
      }
      $boolForThisKey = [];
      if (!empty($boolMust)) {
        $boolForThisKey['filter'] = $boolMust;
      }
      if (!empty($boolMustNot)) {
        $boolForThisKey['must_not'] = $boolMustNot;
      }
      $allKeyQueries[] = ['bool' => $boolForThisKey];
      $queryWillFetch += $bucket['doc_count'];
      // Only need enough matches for 10 records in the preview.
      if ($queryWillFetch >= 10) {
        break;
      }
    }
    if (!isset($query['query']['bool'])) {
      $query['query']['bool'] = [];
    }
    if (!isset($query['query']['bool']['filter'])) {
      $query['query']['bool']['filter'] = [];
    }
    $query['query']['bool']['filter'][] = [
      'bool' => [
        'should' => $allKeyQueries,
      ],
    ];
    $query['aggs']['has_verified_records'] = [
      'filter' => [
        'bool' => [
          'should' => [
            [
              'bool' => [
                'filter' => [
                  ['exists' => ['field' => 'identification.verification_status']],
                ],
                'must_not' => [
                  'term' => [
                    'identification.verification_status' => 'C',
                  ],
                ],
              ],
            ],
            [
              'bool' => [
                'filter' => [
                  ['exists' => ['field' => 'identification.verification_substatus']],
                ],
                'must_not' => [
                  'term' => [
                    'identification.verification_substatus' => '0',
                  ],
                ],
              ],
            ],
          ],
          'minimum_should_match' => 1,
        ],
      ],
    ];
    self::ensureFilteredToCurrentUser($query);
    return $query;
  }

  /**
   * Organise the bulk edit preview data into the correct order.
   *
   * Because we first find the least prevalent combinations of fields that are
   * being changed, then fetch records matching as many combinations as
   * required in order to fetch at least 10 records, it is possible to load
   * many more than 10 records. We don't want the records for highly prevalent
   * combinations to appear in the preview grid in preference to the less
   * prevalent combinations which are more likely to contain errors, so we work
   * through the aggregation keys (which are in order of doc count ascending,
   * so least prevalent combinations first) and find the records that match.
   *
   * @param object $r
   *   Elasticsearch response containing matching records.
   * @param array $allKeys
   *   The aggregation keys from the multi_terms aggregation that can be used
   *   to identify records, in order of least prevalent combination first.
   *
   * @return array
   *   List of 10 records in order of least prevalent changing field
   *   combinations first.
   *
   */
  private static function organiseBulkEditPreview($r, array $allKeys) {
    $organisedList = [];
    $data = json_decode($r);
    foreach ($allKeys as $key) {
      foreach ($data->hits->hits as $record) {
        if (self::recordMatchesKey($record, $key, $_POST['updates'])) {
          $organisedList[] = $record;
          if (count($organisedList) >= 10) {
            break 2;
          }
        }
      }
    }
    return [
      'records' => $organisedList,
      'aggregations' => $data->aggregations,
    ];
  }

  /**
   * Checks if a preview record matches an aggregation key.
   *
   * @param mixed $record
   *   Record returned from Elasticsearch.
   * @param array $key
   *   Key from a multi_terms aggregation.
   * @param array $updates
   *   Updates being applied, used to determine the order of fields in the key.
   *
   * @return bool
   *   True if a match.
   */
  private static function recordMatchesKey($record, array $key, array $updates) {
    $match = TRUE;
    $keyIndex = 0;
    if (!empty($updates['recorder_name'])) {
      if ($key[$keyIndex] === '~N/A~') {
        $match = $match && empty($record->_source->event->recorded_by);
      }
      else {
        $match = $match && $record->_source->event->recorded_by === $key[$keyIndex];
      }
      $keyIndex++;
    }
    if ($match && !empty($updates['date'])) {
      $match = $match && strtotime($record->_source->event->date_start) === strtotime(explode('T', $key[$keyIndex])[0]);
      $match = $match && strtotime($record->_source->event->date_end) === strtotime(explode('T', $key[$keyIndex + 1])[0]);
      $match = $match && $record->_source->event->date_type === $key[$keyIndex + 2];
      $keyIndex += 3;
    }
    if ($match && !empty($_POST['updates']['location_name'])) {
      if ($key[$keyIndex] === '~N/A~') {
        $match = $match && empty($record->_source->location->verbatim_locality);
      }
      else {
        $match = $match && $record->_source->location->verbatim_locality === $key[$keyIndex];
      }
      $keyIndex++;
    }
    if ($match && !empty($_POST['updates']['sref'])) {
      $match = $match && $record->_source->location->input_sref === $key[$keyIndex];
    }

    return $match;
  }

  /**
   * Proxy method that receives a filter and clears the user's custom flags.
   *
   * All custom verification rule flags created by the user within the records
   * identified by the current filter will be cleared.
   *
   * @param int $nid
   *   Node ID for accessing config.
   */
  private static function proxyClearCustomResults($nid) {
    iform_load_helpers(['helper_base']);
    $alias = self::getEsEndpoint();
    $userId = hostsite_get_user_field('indicia_user_id');
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    self::checkPermissionsFilter($_POST, $readAuth, $nid);
    $url = self::$config['indicia']['base_url'] . "index.php/services/rest/custom_verification_rulesets/clear-flags?alias=$alias&user_id=$userId";
    $query = self::buildEsQueryFromRequest($_POST);
    return self::curlPost($url, $query);
  }

  /**
   * Proxy method which runs a custom verification ruleset.
   *
   * Used by the runCustomVerificationRulesets control.
   *
   * @param int $nid
   *   Node ID for accessing config.
   */
  private static function proxyRunCustomRuleset($nid) {
    iform_load_helpers(['helper_base']);
    $alias = self::getEsEndpoint();
    $userId = hostsite_get_user_field('indicia_user_id');
    $rulesetId = $_GET['ruleset_id'];
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    self::checkPermissionsFilter($_POST, $readAuth, $nid);
    $url = self::$config['indicia']['base_url'] . "index.php/services/rest/custom_verification_rulesets/$rulesetId/run-request?alias=$alias&user_id=$userId";
    $query = self::buildEsQueryFromRequest($_POST);
    return self::curlPost($url, $query);
  }

  /**
   * Proxy method for fetching a locations' boundary geom.
   *
   * Used when the `locationBoundaryId` option is set for a `leafletMap`
   * control. The response is cached.
   *
   * @param int $nid
   *   Node ID.
   *
   * @return array
   *   Array containing HTTP status and response message, plus boundary_geom
   *   if it worked.
   */
  private static function getLocationBoundaryGeom($nid) {
    if (empty($_GET['location_id']) || !preg_match('/^\d+$/', $_GET['location_id'])) {
      http_response_code(400);
      return ['code' => 400, 'message' => 'Bad Request'];
    }
    iform_load_helpers(['report_helper']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);

    $response = report_helper::get_report_data([
      'dataSource' => '/library/locations/locations_combined_boundary_transformed',
      'extraParams' => [
        'location_ids' => $_GET['location_id'],
      ],
      'readAuth' => $readAuth,
      'caching' => TRUE,
      'cachePerUser' => FALSE,
    ]);
    if (empty($response)) {
      http_response_code(404);
      return ['code' => 404, 'message' => 'Not Found'];
    }
    return [
      'message' => 'OK',
      'boundary_geom' => $response[0]['geom'],
      '#cache' => [
        'max-age' => 3600,
        'contexts' => ['route', 'url.query_args:location_id'],
      ],
    ];
  }

  /**
   * Parse a comma separated list of location IDs to a unique numeric array.
   *
   * @param string $value
   *   Comma separated location IDs.
   *
   * @return array
   *   List of location IDs.
   */
  private static function parseLocationIdsFromString($value) {
    $ids = array_map('trim', explode(',', $value));
    $ids = array_filter($ids, function ($id) {
      return preg_match('/^\d+$/', $id);
    });
    return array_values(array_unique($ids));
  }

  /**
   * Get all location IDs from user filter definition keys.
   *
   * Includes legacy synonyms location_id and indexed_location_id.
   *
   * @param array $definition
   *   Filter definition.
   *
   * @return array
   *   List of location IDs.
   */
  private static function getDefinitionLocationIds(array $definition) {
    $ids = [];
    $keys = [
      'location_list',
      'location_id',
      'indexed_location_list',
      'indexed_location_id',
    ];
    foreach ($keys as $key) {
      if (!empty($definition[$key])) {
        $ids = array_merge($ids, self::parseLocationIdsFromString($definition[$key]));
      }
    }
    return array_values(array_unique($ids));
  }

  /**
   * Retrieve projected boundaries for a list of location IDs.
   *
   * @param array $locationIds
   *   List of location IDs.
   * @param array $readAuth
   *   Read authentication tokens.
   *
   * @return array
   *   List of associative arrays containing id and geom.
   */
  private static function getLocationGeometriesForMapOverlays(array $locationIds, array $readAuth) {
    require_once 'report_helper.php';
    $geometries = [];
    foreach ($locationIds as $locationId) {
      $boundaryData = report_helper::get_report_data([
        'dataSource' => '/library/locations/locations_combined_boundary_transformed',
        'extraParams' => [
          'location_ids' => $locationId,
        ],
        'readAuth' => $readAuth,
        'caching' => TRUE,
        'cachePerUser' => FALSE,
      ]);
      if (!empty($boundaryData) && !empty($boundaryData[0]['geom'])) {
        $geometries[] = [
          'id' => (int) $locationId,
          'geom' => $boundaryData[0]['geom'],
        ];
      }
    }
    return $geometries;
  }

  /**
   * Build map overlay data from a specific user filter ID.
   *
   * @param int $filterId
   *   User filter ID.
   * @param array $readAuth
   *   Read authentication tokens.
   * @param string $sourceType
   *   Selection source type, e.g. user or permission.
   * @param string $selectionKey
   *   Stable identifier for this selection.
   *
   * @return array|null
   *   Overlay definition or NULL if no data found.
   */
  private static function getMapOverlayFromFilterId($filterId, array $readAuth, $sourceType, $selectionKey) {
    require_once 'report_helper.php';
    $filterData = report_helper::get_report_data([
      'dataSource' => '/library/filters/filter_with_transformed_searcharea',
      'extraParams' => [
        'filter_id' => $filterId,
      ],
      'readAuth' => $readAuth,
      'caching' => TRUE,
      'cachePerUser' => FALSE,
    ]);
    if (empty($filterData)) {
      return NULL;
    }
    $definition = json_decode($filterData[0]['definition'], TRUE);
    if (!is_array($definition)) {
      $definition = [];
    }
    $searchArea = !empty($definition['searchArea'])
      ? $definition['searchArea']
      : (!empty($filterData[0]['search_area']) ? $filterData[0]['search_area'] : NULL);
    $locationIds = self::getDefinitionLocationIds($definition);
    return [
      'selection_key' => $selectionKey,
      'source_type' => $sourceType,
      'filter_id' => (int) $filterId,
      'search_area' => $searchArea,
      'location_ids' => array_map('intval', $locationIds),
      'location_geoms' => self::getLocationGeometriesForMapOverlays($locationIds, $readAuth),
    ];
  }

  /**
   * Get map overlay data for a selected permissions filter value.
   *
   * @param string $value
   *   Permissions filter value.
   * @param array $readAuth
   *   Read authentication tokens.
   * @param string $selectionKey
   *   Stable identifier for this selection.
   *
   * @return array|null
   *   Overlay definition or NULL.
   */
  private static function getMapOverlayFromPermissionsValue($value, array $readAuth, $selectionKey) {
    if (preg_match('/^\d+$/', $value)) {
      return self::getMapOverlayFromFilterId((int) $value, $readAuth, 'permission', $selectionKey);
    }
    if (preg_match('/^f\-(\d+)$/', $value, $matches)) {
      return self::getMapOverlayFromFilterId((int) $matches[1], $readAuth, 'permission', $selectionKey);
    }
    if ($value === 'p-location_collation') {
      $locationId = hostsite_get_user_field('location_collation');
      if (preg_match('/^\d+$/', (string) $locationId)) {
        return [
          'selection_key' => $selectionKey,
          'source_type' => 'permission',
          'filter_id' => NULL,
          'search_area' => NULL,
          'location_ids' => [(int) $locationId],
          'location_geoms' => self::getLocationGeometriesForMapOverlays([(int) $locationId], $readAuth),
        ];
      }
      return NULL;
    }
    if (preg_match('/^g(?:\-(?:my|all))?\-(\d+)$/', $value, $matches)) {
      require_once 'report_helper.php';
      $groupBoundaryData = report_helper::get_report_data([
        'dataSource' => '/library/groups/group_boundary_transformed',
        'extraParams' => [
          'group_id' => $matches[1],
        ],
        'readAuth' => $readAuth,
        'caching' => TRUE,
        'cachePerUser' => FALSE,
      ]);
      if (!empty($groupBoundaryData) && !empty($groupBoundaryData[0]['boundary'])) {
        return [
          'selection_key' => $selectionKey,
          'source_type' => 'permission',
          'filter_id' => NULL,
          'search_area' => $groupBoundaryData[0]['boundary'],
          'location_ids' => [],
          'location_geoms' => [],
        ];
      }
    }
    return NULL;
  }

  /**
   * Get map overlay data for standardParams filter selections.
   *
   * @param array $readAuth
   *   Read authentication tokens.
   * @param string $selectionKey
   *   Stable identifier for this selection.
   *
   * @return array|null
   *   Overlay definition or NULL when no standard params are provided.
   */
  private static function getMapOverlayFromStandardParams(array $readAuth, $selectionKey) {
    $searchArea = !empty($_GET['standard_search_area']) ? $_GET['standard_search_area'] : NULL;
    $locationIds = !empty($_GET['standard_location_ids'])
      ? self::parseLocationIdsFromString($_GET['standard_location_ids'])
      : [];
    if (empty($searchArea) && empty($locationIds)) {
      return NULL;
    }
    return [
      'selection_key' => $selectionKey,
      'source_type' => 'standard',
      'filter_id' => NULL,
      'search_area' => $searchArea,
      'location_ids' => array_map('intval', $locationIds),
      'location_geoms' => self::getLocationGeometriesForMapOverlays($locationIds, $readAuth),
    ];
  }

  /**
   * Parse overlay selections from request.
   *
  * New format is overlay_keys[]=source|value, where source is user,
  * permission or standard. Supports legacy filter_ids as user selections.
   *
   * @return array
   *   List of valid selection keys.
   */
  private static function getOverlaySelectionKeysFromRequest() {
    $selectionKeys = [];
    if (!empty($_GET['overlay_keys'])) {
      $rawKeys = is_array($_GET['overlay_keys']) ? $_GET['overlay_keys'] : [$_GET['overlay_keys']];
      foreach ($rawKeys as $key) {
        if (preg_match('/^(user|permission|standard)\|[A-Za-z0-9_\-]+$/', (string) $key)) {
          $selectionKeys[] = $key;
        }
      }
    }
    // Backward compatibility for numeric filter IDs.
    if (count($selectionKeys) === 0 && !empty($_GET['filter_ids']) && preg_match('/^\d+(,\d+)*$/', $_GET['filter_ids'])) {
      foreach (self::parseLocationIdsFromString($_GET['filter_ids']) as $id) {
        $selectionKeys[] = "user|$id";
      }
    }
    return array_values(array_unique($selectionKeys));
  }

  /**
   * Get map overlay geometry for selected user filters.
   *
   * Returns searchArea WKT and per-location boundary WKT so the client can
   * render temporary map overlays while a user filter is active.
   *
   * @param int $nid
   *   Node ID.
   *
   * @return array
   *   Overlay definitions keyed by filter ID.
   */
  private static function getUserFilterMapOverlays($nid) {
    $selectionKeys = self::getOverlaySelectionKeysFromRequest();
    if (count($selectionKeys) === 0) {
      http_response_code(400);
      return ['code' => 400, 'message' => 'Bad Request'];
    }
    iform_load_helpers(['helper_base', 'report_helper']);
    $conn = iform_get_connection_details($nid);
    $readAuth = helper_base::get_read_auth($conn['website_id'], $conn['password']);
    $overlays = [];
    foreach ($selectionKeys as $selectionKey) {
      list($sourceType, $selectionValue) = explode('|', $selectionKey, 2);
      if ($sourceType === 'permission') {
        $overlay = self::getMapOverlayFromPermissionsValue($selectionValue, $readAuth, $selectionKey);
      }
      elseif ($sourceType === 'standard') {
        $overlay = self::getMapOverlayFromStandardParams($readAuth, $selectionKey);
      }
      else {
        $overlay = preg_match('/^\d+$/', $selectionValue)
          ? self::getMapOverlayFromFilterId((int) $selectionValue, $readAuth, 'user', $selectionKey)
          : NULL;
      }
      if (!empty($overlay)) {
        $overlays[] = $overlay;
      }
    }
    return [
      'message' => 'OK',
      'overlays' => $overlays,
      '#cache' => [
        // Keep endpoint responses specific to the selected overlay keys and
        // current user to avoid stale or cross-user boundary reuse.
        'max-age' => 3600,
        'contexts' => [
          'route',
          'url.query_args:overlay_keys',
          'url.query_args:filter_ids',
          'url.query_args:standard_search_area',
          'url.query_args:standard_location_ids',
          'user',
        ],
      ],
    ];
  }

}
