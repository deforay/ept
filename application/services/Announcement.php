<?php

class Application_Service_Announcement
{
    public function composeNewAnnouncement($params)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db->beginTransaction();
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        try {

            $announcmentdb = new Application_Model_DbTable_Announcement();
            $lastId = $announcmentdb->saveNewAnnouncement($params);
            if ($lastId > 0) {
                $commonServices = new Application_Service_Common();
                $notParticipatedMailContent = $commonServices->getEmailTemplate('announcement');
                $sQuery = $db->select()->from(['sp' => 'shipment_participant_map'], ['sp.participant_id', 'sp.map_id', 'sp.last_not_participated_mail_count', 'sp.final_result'])
                    ->joinLeft(['s' => 'shipment'], 's.shipment_id=sp.shipment_id', ['s.shipment_code', 's.shipment_code'])
                    ->joinLeft(['d' => 'distributions'], 'd.distribution_id = s.distribution_id', ['distribution_code', 'distribution_date'])
                    ->joinLeft(['p' => 'participant'], 'p.participant_id=sp.participant_id', ['p.email', 'participantName' => new Zend_Db_Expr(Application_Model_DbTable_Participants::participantNameGroupConcatExpr('p'))])
                    ->joinLeft(['sl' => 'scheme_list'], 'sl.scheme_id=s.scheme_type', ['SCHEME' => 'sl.scheme_name'])
                    // Same non-participation test as Shipments::getShipmentNotParticipated().
                    // An empty shipment_test_date does not mean "did not take part": it is
                    // cleared on purpose when a lab declares it could not test, and a late or
                    // date-less submission is still a submission. Ask response_status instead.
                    ->where('NOT ' . Application_Service_Evaluation::sqlResponseSubmitted('sp'))
                    ->where('sp.participant_id IN (?)', array_map('intval', (array) $params['participants']))
                    ->group('sp.participant_id');
                $participantEmails = $db->fetchAll($sQuery);
                foreach ($participantEmails as $participantDetails) {
                    if ($participantDetails['email'] != '') {
                        $subject = $params['subject'];
                        $message = $params['message'];
                        $fromEmail = $notParticipatedMailContent['mail_from'];
                        $fromFullName = $notParticipatedMailContent['from_name'];
                        $toEmail = $participantDetails['email'];
                        $cc = $notParticipatedMailContent['mail_cc'];
                        $bcc = $notParticipatedMailContent['mail_bcc'];
                        $tempId = $commonServices->insertTempMail($toEmail, $cc, $bcc, $subject, $message, $fromEmail, $fromFullName);
                    }
                }
                // Push notification section
                $pushQuery = $db->select()
                    ->from(['s' => 'shipment'], ['s.shipment_code', 's.shipment_code'])
                    ->join(['sp' => 'shipment_participant_map'], 'sp.shipment_id=s.shipment_id', ['sp.shipment_id', 'sp.participant_id', 'sp.map_id', 'sp.last_not_participated_mail_count', 'sp.final_result'])
                    ->joinLeft(['d' => 'distributions'], 'd.distribution_id = s.distribution_id', ['distribution_code', 'distribution_date'])
                    ->joinLeft(['p' => 'participant'], 'p.participant_id=sp.participant_id', ['p.email', 'participantName' => new Zend_Db_Expr(Application_Model_DbTable_Participants::participantNameGroupConcatExpr('p'))])
                    ->joinLeft(['sl' => 'scheme_list'], 'sl.scheme_id=s.scheme_type', ['SCHEME' => 'sl.scheme_name'])
                    ->join(['pmm' => 'participant_manager_map'], 'pmm.participant_id=sp.participant_id', ['dm_id'])
                    ->join(['dm' => 'data_manager'], 'pmm.dm_id=dm.dm_id', ['primary_email', 'push_notify_token'])
                    ->where('sp.participant_id IN (?)', array_map('intval', (array) $params['participants']))
                    ->group('dm.dm_id');
                // die($pushQuery);
                $dmDetails = $db->fetchAll($pushQuery);
                if (count($dmDetails) > 0) {
                    foreach ($dmDetails as $dm) {
                        $datamanagers[] = $dm['dm_id'];
                    }
                }
                if ($lastId > 0 && $tempId > 0) {
                    $db->commit();
                    $alertMsg->message = Zend_Registry::get('translate')->_('New announcement created successfully');
                } else {
                    $db->rollBack();
                    $alertMsg->message = Zend_Registry::get('translate')->_('Something went wrong. Please try again later.');
                }
            }
            return $lastId;
        } catch (Throwable $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            // Thus all changes are committed together, or none are.
            $db->rollBack();
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            $alertMsg->message = Zend_Registry::get('translate')->_('Something went wrong. Please try again later.');
            return null;
        }
    }
}
