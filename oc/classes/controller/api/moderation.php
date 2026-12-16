<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Endpoint API protetto da token per la moderazione automatizzata degli annunci.
 *
 * Rotte disponibili (via route `api` in oc/config/routes.php):
 * - GET  /api/v1/moderation/pending
 * - POST /api/v1/moderation/apply
 */
class Controller_Api_Moderation extends Kohana_Controller {

    /**
     * @var array
     */
    protected $_mod_config = array();

    public function before()
    {
        parent::before();

        $this->auto_render = FALSE;
        $this->response->headers('Content-Type', 'application/json; charset=utf-8');
        $this->response->headers('Cache-Control', 'no-store, no-cache, must-revalidate');

        $config_path = APPPATH . 'config/moderation_api.php';
        if (! is_file($config_path))
        {
            $this->_json_error('Moderation API not configured', 503);
        }

        $config = include $config_path;
        if (! is_array($config) || empty($config['enabled']) || empty($config['token']))
        {
            $this->_json_error('Moderation API disabled', 503);
        }

        $this->_mod_config = $config;

        $provided_token = $this->_extract_token();
        if ($provided_token === '' || ! hash_equals((string) $config['token'], $provided_token))
        {
            $this->_json_error('Unauthorized', 401);
        }
    }

    /**
     * GET /api/v1/moderation/pending
     * Restituisce gli annunci in stato STATUS_NOPUBLISHED con testo, metadati e URL immagini.
     */
    public function action_pending()
    {
        if ($this->request->method() !== HTTP_Request::GET)
        {
            $this->_json_error('Method not allowed', 405);
        }

        $limit = (int) $this->request->query('limit');
        if ($limit <= 0)
        {
            $limit = 50;
        }
        elseif ($limit > 100)
        {
            $limit = 100;
        }

        $ads = (new Model_Ad())
            ->where('status', '=', Model_Ad::STATUS_NOPUBLISHED)
            ->order_by('created', 'desc')
            ->limit($limit)
            ->find_all();

        $now = time();
        $items = array();

        foreach ($ads as $ad)
        {
            $created_ts = ! empty($ad->created) ? strtotime($ad->created) : FALSE;
            $age_days = ($created_ts !== FALSE) ? round(($now - $created_ts) / 86400, 2) : NULL;

            $raw_images = $ad->get_images();
            $images = array();
            foreach ($raw_images as $idx => $img_set)
            {
                $images[] = array(
                    'index' => $idx,
                    'thumb' => isset($img_set['thumb']) ? $this->_abs_url($img_set['thumb']) : NULL,
                    'image' => isset($img_set['image']) ? $this->_abs_url($img_set['image']) : NULL,
                );
            }

            $category_name = ($ad->category->loaded()) ? $ad->category->name : NULL;
            $location_name = ($ad->location->loaded()) ? $ad->location->name : NULL;
            $user_data = array(
                'id_user' => (int) $ad->id_user,
                'name'    => $ad->user->loaded() ? $ad->user->name : NULL,
                'email'   => $ad->user->loaded() ? $ad->user->email : NULL,
                'status'  => $ad->user->loaded() ? (int) $ad->user->status : NULL,
            );

            $items[] = array(
                'id_ad'           => (int) $ad->id_ad,
                'title'           => (string) $ad->title,
                'description'     => (string) $ad->description,
                'price'           => $ad->price,
                'price_formatted' => i18n::money_format($ad->price),
                'created'         => $ad->created,
                'age_days'        => $age_days,
                'has_images'      => (int) $ad->has_images,
                'images_count'    => count($images),
                'images'          => $images,
                'website'         => (string) $ad->website,
                'phone'           => (string) $ad->phone,
                'address'         => (string) $ad->address,
                'category'        => array(
                    'id'   => (int) $ad->id_category,
                    'name' => $category_name,
                ),
                'location'        => array(
                    'id'   => (int) $ad->id_location,
                    'name' => $location_name,
                ),
                'user'            => $user_data,
            );
        }

        $this->_json_response(array(
            'ok'          => TRUE,
            'server_time' => date('c', $now),
            'count'       => count($items),
            'ads'         => $items,
        ));
    }

    /**
     * POST /api/v1/moderation/apply
     * Body JSON: { "dry_run": bool, "publish": [id...], "spam": [id...], "delete": [id...] }
     */
    public function action_apply()
    {
        if ($this->request->method() !== HTTP_Request::POST)
        {
            $this->_json_error('Method not allowed', 405);
        }

        $raw_body = $this->request->body();
        if ($raw_body === '' || $raw_body === NULL)
        {
            $raw_body = file_get_contents('php://input');
        }

        $payload = json_decode((string) $raw_body, TRUE);
        if (! is_array($payload))
        {
            $this->_json_error('Invalid JSON body', 400);
        }

        $dry_run       = ! empty($payload['dry_run']);
        $rotate_items  = is_array($payload['rotate_images'] ?? NULL) ? $payload['rotate_images'] : array();
        $publish_ids   = $this->_sanitize_ids($payload['publish'] ?? array());
        $spam_ids      = $this->_sanitize_ids($payload['spam'] ?? array());
        $delete_ids    = $this->_sanitize_ids($payload['delete'] ?? array());

        $min_delete_age = isset($this->_mod_config['delete_min_age_days'])
            ? (float) $this->_mod_config['delete_min_age_days']
            : 7.0;

        $results = array(
            'rotated'   => array(),
            'published' => array(),
            'spammed'   => array(),
            'deleted'   => array(),
            'skipped'   => array(),
            'errors'    => array(),
        );

        // Esegue prima eventuali rotazioni richieste sulle immagini (cosi' la pubblicazione trova gia' le foto corrette)
        foreach ($rotate_items as $rot)
        {
            if (! is_array($rot))
            {
                continue;
            }

            $id_ad   = isset($rot['id_ad']) ? (int) $rot['id_ad'] : 0;
            $index   = isset($rot['index']) ? (int) $rot['index'] : 1;
            $degrees = isset($rot['degrees']) ? (int) $rot['degrees'] : 0;

            if ($degrees === -90)
            {
                $degrees = 270;
            }

            if ($id_ad <= 0 || $index <= 0 || ! in_array($degrees, array(90, 180, 270), TRUE))
            {
                $results['skipped'][] = array(
                    'id_ad'  => $id_ad,
                    'action' => 'rotate',
                    'reason' => 'Invalid rotate_images parameters (allowed degrees: 90, 180, 270)',
                );
                continue;
            }

            $ad = new Model_Ad($id_ad);
            if (! $ad->loaded())
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'rotate', 'reason' => 'Not found');
                continue;
            }
            if ((int) $ad->status !== Model_Ad::STATUS_NOPUBLISHED)
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'rotate', 'reason' => 'Status is not pending (' . $ad->status . ')');
                continue;
            }

            $route = $ad->image_path();
            if ($route === FALSE)
            {
                $results['errors'][] = array('id_ad' => $id_ad, 'action' => 'rotate', 'error' => 'Image path not available');
                continue;
            }

            $orig_file  = DOCROOT . $route . $ad->seotitle . '_' . $index . '.jpg';
            $thumb_file = DOCROOT . $route . 'thumb_' . $ad->seotitle . '_' . $index . '.jpg';

            if (! is_file($orig_file) && ! is_file($thumb_file))
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'rotate', 'reason' => 'Image index ' . $index . ' not found on disk');
                continue;
            }

            if ($dry_run)
            {
                $results['rotated'][] = array('id_ad' => $id_ad, 'index' => $index, 'degrees' => $degrees, 'dry_run' => TRUE);
                continue;
            }

            try
            {
                $quality = (int) core::config('image.quality');
                if ($quality <= 0 || $quality > 100)
                {
                    $quality = 95;
                }

                $width_thumb  = (int) core::config('image.width_thumb');
                $height_thumb = core::config('image.height_thumb');
                $height_thumb = is_numeric($height_thumb) ? (int) $height_thumb : NULL;

                if (is_file($orig_file))
                {
                    Image::factory($orig_file)->orientate()->rotate($degrees)->save($orig_file, $quality);

                    // Rigenera la miniatura dall'originale gia' ruotato con le stesse proporzioni di Model_Ad::save_image_file()
                    if ($width_thumb > 0)
                    {
                        Image::factory($orig_file)
                            ->resize($width_thumb, $height_thumb, Image::INVERSE)
                            ->save($thumb_file, $quality);

                        if ($height_thumb !== NULL)
                        {
                            $thumb_size = getimagesize($thumb_file);
                            if ($thumb_size !== FALSE && ($thumb_size[1] > $height_thumb || $thumb_size[0] > $width_thumb))
                            {
                                Image::factory($thumb_file)
                                    ->crop($width_thumb, $height_thumb)
                                    ->save($thumb_file, $quality);
                            }
                        }
                    }
                    elseif (is_file($thumb_file))
                    {
                        Image::factory($thumb_file)->orientate()->rotate($degrees)->save($thumb_file, $quality);
                    }
                }
                elseif (is_file($thumb_file))
                {
                    Image::factory($thumb_file)->orientate()->rotate($degrees)->save($thumb_file, $quality);
                }

                // Svuota eventuale cache imagefly per questo annuncio cosi' homepage e liste rigenerano subito il crop
                $imagefly_cache_dir = DOCROOT . 'images/cache/' . $route;
                if (is_dir($imagefly_cache_dir))
                {
                    foreach (glob($imagefly_cache_dir . '*') as $cached_item)
                    {
                        if (is_file($cached_item))
                        {
                            @unlink($cached_item);
                        }
                    }
                }

                $ad->last_modified = Date::unix2mysql();
                $ad->save();

                $results['rotated'][] = array('id_ad' => $id_ad, 'index' => $index, 'degrees' => $degrees, 'dry_run' => FALSE);
            }
            catch (Exception $e)
            {
                $results['errors'][] = array('id_ad' => $id_ad, 'action' => 'rotate', 'error' => $e->getMessage());
            }
        }

        foreach ($publish_ids as $id_ad)
        {
            $ad = new Model_Ad($id_ad);
            if (! $ad->loaded())
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'publish', 'reason' => 'Not found');
                continue;
            }
            if ((int) $ad->status !== Model_Ad::STATUS_NOPUBLISHED)
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'publish', 'reason' => 'Status is not pending (' . $ad->status . ')');
                continue;
            }

            if (Core::config('general.subscriptions') == TRUE AND
                $ad->user->subscription()->loaded() AND
                $ad->user->subscription()->amount_ads_left <= 0 AND
                $ad->user->subscription()->amount_ads_left != -1)
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'publish', 'reason' => 'User subscription has no ads left');
                continue;
            }

            if ($dry_run)
            {
                $results['published'][] = array('id_ad' => $id_ad, 'title' => $ad->title, 'dry_run' => TRUE);
                continue;
            }

            try
            {
                if ($ad->published == NULL OR
                    ($ad->published != NULL AND
                    (core::config('payment.pay_to_go_on_top') == 0 OR
                    core::config('payment.to_top') == FALSE)))
                {
                    $ad->published = Date::unix2mysql();
                }

                $ad->status = Model_Ad::STATUS_PUBLISHED;
                $ad->save();

                Model_Subscription::new_ad($ad->user);
                Model_Subscribe::notify($ad);

                if (! is_null($ad->featured) AND Core::config('advertisement.social_post_only_featured') == TRUE)
                {
                    Social::social_post_featured_ad($ad);
                }
                else
                {
                    Social::post_ad($ad, $ad->get_first_image('image'));
                }

                // Notifica email di attivazione all'utente (come Controller_Panel_Ad::multiple_mails)
                $cat = $ad->category;
                $usr = $ad->user;
                if ($usr->loaded() AND $cat->loaded())
                {
                    $url_ql = $usr->ql('ad', array(
                        'category' => $cat->seoname,
                        'seotitle' => $ad->seotitle,
                    ), TRUE);

                    $usr->email('ads-activated', array(
                        '[USER.OWNER]' => $usr->name,
                        '[URL.QL]'     => $url_ql,
                        '[AD.NAME]'    => $ad->title,
                    ));
                }

                $results['published'][] = array('id_ad' => $id_ad, 'title' => $ad->title, 'dry_run' => FALSE);
            }
            catch (Exception $e)
            {
                $results['errors'][] = array('id_ad' => $id_ad, 'action' => 'publish', 'error' => $e->getMessage());
            }
        }

        foreach ($spam_ids as $id_ad)
        {
            $ad = new Model_Ad($id_ad);
            if (! $ad->loaded())
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'spam', 'reason' => 'Not found');
                continue;
            }
            if ((int) $ad->status !== Model_Ad::STATUS_NOPUBLISHED)
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'spam', 'reason' => 'Status is not pending (' . $ad->status . ')');
                continue;
            }

            if ($dry_run)
            {
                $results['spammed'][] = array('id_ad' => $id_ad, 'title' => $ad->title, 'dry_run' => TRUE);
                continue;
            }

            try
            {
                if ($ad->user->loaded())
                {
                    $ad->user->user_spam();
                }
                $ad->status = Model_Ad::STATUS_SPAM;
                $ad->save();

                $results['spammed'][] = array('id_ad' => $id_ad, 'title' => $ad->title, 'dry_run' => FALSE);
            }
            catch (Exception $e)
            {
                $results['errors'][] = array('id_ad' => $id_ad, 'action' => 'spam', 'error' => $e->getMessage());
            }
        }

        $now = time();
        foreach ($delete_ids as $id_ad)
        {
            $ad = new Model_Ad($id_ad);
            if (! $ad->loaded())
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'delete', 'reason' => 'Not found');
                continue;
            }
            if ((int) $ad->status !== Model_Ad::STATUS_NOPUBLISHED)
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'delete', 'reason' => 'Status is not pending (' . $ad->status . ')');
                continue;
            }

            // Doppia guardia di sicurezza: elimina solo se senza immagini E >= 7 giorni
            $images = $ad->get_images();
            $created_ts = ! empty($ad->created) ? strtotime($ad->created) : FALSE;
            $age_days = ($created_ts !== FALSE) ? (($now - $created_ts) / 86400) : 0.0;

            if ((int) $ad->has_images > 0 || count($images) > 0)
            {
                $results['skipped'][] = array('id_ad' => $id_ad, 'action' => 'delete', 'reason' => 'Refused: ad has images');
                continue;
            }
            if ($age_days < $min_delete_age)
            {
                $results['skipped'][] = array(
                    'id_ad'  => $id_ad,
                    'action' => 'delete',
                    'reason' => sprintf('Refused: ad age %.2f days < %.1f days', $age_days, $min_delete_age),
                );
                continue;
            }

            if ($dry_run)
            {
                $results['deleted'][] = array('id_ad' => $id_ad, 'title' => $ad->title, 'dry_run' => TRUE);
                continue;
            }

            try
            {
                $title = $ad->title;
                $ad->delete();
                $results['deleted'][] = array('id_ad' => $id_ad, 'title' => $title, 'dry_run' => FALSE);
            }
            catch (Exception $e)
            {
                $results['errors'][] = array('id_ad' => $id_ad, 'action' => 'delete', 'error' => $e->getMessage());
            }
        }

        $this->_audit_log($dry_run, $results);

        $this->_json_response(array(
            'ok'      => TRUE,
            'dry_run' => $dry_run,
            'results' => $results,
        ));
    }

    protected function _extract_token()
    {
        $header_token = $this->request->headers('x-moderation-token');
        if (! empty($header_token))
        {
            return trim((string) $header_token);
        }

        if (! empty($_SERVER['HTTP_X_MODERATION_TOKEN']))
        {
            return trim((string) $_SERVER['HTTP_X_MODERATION_TOKEN']);
        }

        $auth = ! empty($_SERVER['HTTP_AUTHORIZATION'])
            ? $_SERVER['HTTP_AUTHORIZATION']
            : (string) $this->request->headers('authorization');

        if (stripos($auth, 'Bearer ') === 0)
        {
            return trim(substr($auth, 7));
        }

        return '';
    }

    protected function _sanitize_ids($list)
    {
        if (! is_array($list))
        {
            return array();
        }

        $ids = array();
        foreach ($list as $val)
        {
            $id = (int) $val;
            if ($id > 0)
            {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    protected function _abs_url($url)
    {
        if (empty($url))
        {
            return $url;
        }
        if (preg_match('#^https?://#i', $url))
        {
            return $url;
        }

        return URL::base('https', TRUE) . ltrim($url, '/');
    }

    protected function _audit_log($dry_run, $results)
    {
        $log_file = APPPATH . 'logs/moderation_api.log';
        $line = sprintf(
            "[%s] dry_run=%s rotated=%d published=%d spammed=%d deleted=%d skipped=%d errors=%d\n",
            date('c'),
            $dry_run ? '1' : '0',
            isset($results['rotated']) ? count($results['rotated']) : 0,
            count($results['published']),
            count($results['spammed']),
            count($results['deleted']),
            count($results['skipped']),
            count($results['errors'])
        );

        @file_put_contents($log_file, $line, FILE_APPEND | LOCK_EX);
    }

    protected function _json_response($data, $status = 200)
    {
        $this->response->status($status);
        $this->response->body(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    protected function _json_error($message, $status = 400)
    {
        $this->response->status($status);
        $this->response->body(json_encode(array(
            'ok'    => FALSE,
            'error' => $message,
        ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        echo $this->response->send_headers()->body();
        exit;
    }
}
