<?php
/**
 * Handles the editorial decision workflow.
 */

if (!defined('ABSPATH')) {
    exit;
}

class SciFlow_Editorial
{

    private $status_manager;
    private $email;

    public function __construct(SciFlow_Status_Manager $status_manager, SciFlow_Email $email)
    {
        $this->status_manager = $status_manager;
        $this->email = $email;
    }

    /**
     * Assign a reviewer to an article.
     */
    public function assign_reviewer($post_id, $reviewer_id)
    {
        if (!current_user_can('assign_sciflow_reviewers') || !SciFlow_Security::can_manage_submission($post_id)) {
            return new WP_Error('unauthorized', __('Permissão insuficiente.', 'sciflow-wp'));
        }

        $current = $this->status_manager->get_status($post_id);
        // Reassignment while the evaluation is pending (e.g. the reviewer is unavailable).
        $reassign = 'em_avaliacao' === $current;
        if (!$reassign && !in_array($current, array('submetido', 'apto_revisao'), true)) {
            return new WP_Error('invalid_status', __('O trabalho precisa estar com status "Submetido" ou "Apto para Revisão".', 'sciflow-wp'));
        }

        // Verify reviewer role.
        $user = get_userdata($reviewer_id);
        if (!$user) {
            return new WP_Error('invalid_user', __('Usuário não encontrado.', 'sciflow-wp'));
        }

        $allowed_roles = array('sciflow_revisor', 'sciflow_editor', 'administrator', 'sciflow_semco_revisor', 'sciflow_enfrute_revisor');
        if (!array_intersect($allowed_roles, $user->roles) && !user_can($reviewer_id, 'manage_sciflow')) {
            return new WP_Error('not_reviewer', __('O usuário não tem papel de revisor.', 'sciflow-wp'));
        }

        // Editors/admins may review or audit their own work.
        // Only block the conflict for regular users without manage_sciflow.
        $author_id = get_post_field('post_author', $post_id);
        if ((int)$reviewer_id === (int)$author_id && !current_user_can('manage_sciflow')) {
            return new WP_Error('invalid_reviewer', __('O autor do trabalho não pode ser atribuído como revisor de seu próprio trabalho.', 'sciflow-wp'));
        }

        if ($reassign) {
            if ((int) get_post_meta($post_id, '_sciflow_reviewer_id', true) === (int) $reviewer_id) {
                return new WP_Error('same_reviewer', __('Este revisor já está designado.', 'sciflow-wp'));
            }
            update_post_meta($post_id, '_sciflow_reviewer_id', $reviewer_id);
            $this->add_message($post_id, 'editor', __('O trabalho foi redistribuído para outro revisor.', 'sciflow-wp'));
            $this->email->send_assigned_reviewer($post_id, $reviewer_id);
            return true;
        }

        update_post_meta($post_id, '_sciflow_reviewer_id', $reviewer_id);
        update_post_meta($post_id, '_sciflow_assigned_at', current_time('mysql'));
        $result = $this->status_manager->transition($post_id, 'em_avaliacao');

        if (!is_wp_error($result)) {
            $this->email->send_assigned_reviewer($post_id, $reviewer_id);
            $this->email->send_evaluation_notification($post_id);
        }

        return $result;
    }

    /**
     * Editor makes a decision on the article.
     *
     * @param string $decision 'approve', 'reject', or 'return_to_author'.
     */
    public function make_decision($post_id, $decision, $notes = '', $args = array())
    {
        if (!SciFlow_Security::can_manage_submission($post_id)) {
            return new WP_Error('unauthorized', __('Permissão insuficiente.', 'sciflow-wp'));
        }

        // Editors and admins (manage_sciflow) may decide on their own work.
        // This check is already covered by the manage_sciflow gate above.

        $current = $this->status_manager->get_status($post_id);
        if (!in_array($current, array('aguardando_decisao', 'submetido_com_revisao', 'submetido'), true)) {
            return new WP_Error('invalid_status', __('O trabalho precisa estar submetido ou aguardando decisão para receber um parecer editorial.', 'sciflow-wp'));
        }

        // Limited correction rounds (e.g. a single round).
        if ('return_to_author' === $decision && !SciFlow_Profile::can_request_corrections($post_id)) {
            return new WP_Error('max_rounds', __('Este trabalho já passou pela rodada de correções permitida. Decida entre aceitar ou rejeitar.', 'sciflow-wp'));
        }

        if (!empty($notes)) {
            $this->add_message($post_id, 'editor', $notes);
        }

        update_post_meta($post_id, '_sciflow_editorial_notes', wp_kses_post($notes)); // Keep for BC for now

        $status_map = array(
            'approve' => 'aprovado',
            'reject' => 'reprovado',
            'approved_with_considerations' => 'aprovado_com_consideracoes',
            'return_to_author' => 'em_correcao',
            'return_to_reviewer' => 'em_avaliacao',
            'apto_revisao' => 'apto_revisao',
            'apto_publicacao' => 'apto_publicacao',
        );

        if (!isset($status_map[$decision])) {
            return new WP_Error('invalid_decision', __('Decisão inválida.', 'sciflow-wp'));
        }

        $new_status = $status_map[$decision];
        update_post_meta($post_id, '_sciflow_decision', $decision);

        $result = $this->status_manager->transition($post_id, $new_status);

        if (!is_wp_error($result)) {
            update_post_meta($post_id, '_sciflow_decided_at', current_time('mysql'));
            if ('return_to_author' === $decision) {
                $rounds = (int) get_post_meta($post_id, '_sciflow_correction_rounds', true);
                update_post_meta($post_id, '_sciflow_correction_rounds', $rounds + 1);
            }
            if ('approve' === $decision && !empty($args['modality']) && in_array($args['modality'], array('oral', 'poster'), true)) {
                update_post_meta($post_id, '_sciflow_modality_final', $args['modality']);
            }

            $this->email->send_editorial_decision($post_id, $decision, $notes);

            if ($decision === 'return_to_reviewer') {
                $this->email->send_returned_to_reviewer($post_id);
            }

            if ($decision === 'approve' && SciFlow_Profile::poster_workflow()) {
                $this->email->send_poster_request($post_id);
            }
        }

        return $result;
    }

    /**
     * Editor makes a decision on a submitted poster.
     *
     * @param string $decision 'approve_poster', 'reject_poster', or 'request_new_poster'.
     */
    public function make_poster_decision($post_id, $decision, $notes = '')
    {
        if (!SciFlow_Security::can_manage_submission($post_id)) {
            return new WP_Error('unauthorized', __('Permissão insuficiente.', 'sciflow-wp'));
        }

        // Editors and admins (manage_sciflow) may decide on their own poster.
        // The manage_sciflow gate above already ensures only editors/admins reach here.

        $poster_id = get_post_meta($post_id, '_sciflow_poster_id', true);
        if (!$poster_id) {
            return new WP_Error('no_poster', __('O trabalho precisa ter um pôster enviado para receber uma decisão.', 'sciflow-wp'));
        }

        $status_map = array(
            'approve_poster'     => 'apto_publicacao',
            'reject_poster'      => 'poster_reprovado',
            'request_new_poster' => 'poster_em_correcao',
        );

        if (!isset($status_map[$decision])) {
            return new WP_Error('invalid_decision', __('Decisão inválida.', 'sciflow-wp'));
        }

        if (!empty($notes)) {
            $this->add_message($post_id, 'editor', $notes);
            update_post_meta($post_id, '_sciflow_poster_editorial_notes', wp_kses_post($notes));
        }

        $new_status = $status_map[$decision];
        $result = $this->status_manager->transition($post_id, $new_status);

        if (!is_wp_error($result)) {
            $this->email->send_editorial_decision($post_id, $decision, $notes);
        }

        return $result;
    }

    /**
     * Get all articles for a specific event that need editorial attention.
     */
    public function get_event_articles($event, $status = null)
    {
        $post_type = SciFlow_Status_Manager::get_post_type_for_event($event);
        if (!$post_type) {
            return array();
        }

        $current_user_id = get_current_user_id();

        $args = array(
            'post_type' => $post_type,
            'posts_per_page' => -1,
            'post_status' => 'any',
            // 'author__not_in' => array($current_user_id),
        );

        if ($status) {
            $args['meta_query'] = array(
                array(
                    'key' => '_sciflow_status',
                    'value' => $status,
                ),
            );
        }

        $query = new WP_Query($args);
        $posts = $query->posts;

        if (!empty($posts)) {
            $visual_ids = array();
            foreach ($posts as $post) {
                $visual_ids[$post->ID] = (int) SciFlow_Status_Manager::get_visual_id($post->ID);
            }
            usort($posts, function ($a, $b) use ($visual_ids) {
                return $visual_ids[$b->ID] <=> $visual_ids[$a->ID];
            });
        }

        return $posts;
    }

    /**
     * Add a message to the history.
     */
    public function add_message($post_id, $role, $content)
    {
        $history = get_post_meta($post_id, '_sciflow_message_history', true);
        if (!is_array($history)) {
            $history = array();
        }

        $history[] = array(
            'role' => $role,
            'content' => wp_kses_post($content),
            'timestamp' => current_time('mysql'),
            'user_id' => get_current_user_id(),
        );

        update_post_meta($post_id, '_sciflow_message_history', $history);
    }

    /**
     * Get message history.
     */
    public static function get_message_history($post_id)
    {
        $history = get_post_meta($post_id, '_sciflow_message_history', true);
        return is_array($history) ? $history : array();
    }

    /**
     * Get all reviewers available.
     */
    public function get_reviewers()
    {
        return get_users(array(
            'role__in' => array('sciflow_revisor', 'sciflow_editor', 'sciflow_semco_revisor', 'sciflow_enfrute_revisor'),
            'orderby' => 'display_name',
        ));
    }

    /**
     * Get all speaker talks (lectures).
     */
    public function get_all_lectures()
    {
        $args = array(
            'post_type' => 'sciflow_palestra',
            'posts_per_page' => -1,
            'post_status' => 'publish',
        );

        $query = new WP_Query($args);
        $posts = $query->posts;

        if (!empty($posts)) {
            usort($posts, function($a, $b) {
                $time_a = strtotime($a->post_date);
                $time_b = strtotime($b->post_date);
                if ($time_a === $time_b) {
                    return $b->ID <=> $a->ID;
                }
                return $time_b <=> $time_a;
            });
        }

        return $posts;
    }
}
