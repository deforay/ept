<?php

class Application_Model_DbTable_HomeBanner extends Zend_Db_Table_Abstract
{
    protected $_name = 'home_banner';
    protected $_primary = 'banner_id';

    public function updateHomeBannerDetails($params)
    {
        $result = 0;
        if (isset($_FILES['home_banner']['name']) && trim($_FILES['home_banner']['name']) != '') {
            $uploadDirectory = realpath(UPLOAD_PATH);
            // Remove the existing image. The posted value is only a flag; the
            // file name comes from the database.
            if (isset($params['existImage']) && trim($params['existImage']) != '') {
                $stored = $this->getAdapter()->fetchOne(
                    $this->select()->from($this->_name, ['image'])->where('banner_id = ?', 1)
                );
                $storedName = basename((string) $stored);
                if ($storedName !== '' && $storedName !== '.' && $storedName !== '..') {
                    $existingPath = $uploadDirectory . DIRECTORY_SEPARATOR . 'home-banner' . DIRECTORY_SEPARATOR . $storedName;
                    if (is_file($existingPath)) {
                        unlink($existingPath);
                        $this->update(['image' => ''], 'banner_id = 1');
                    }
                }
            }
            $fileName = preg_replace('/[^A-Za-z0-9.]/', '-', $_FILES['home_banner']['name']);
            $fileName = str_replace(' ', '-', $fileName);
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
            $extension = strtolower(pathinfo($uploadDirectory . DIRECTORY_SEPARATOR . $fileName, PATHINFO_EXTENSION));
            $imageName = 'home_banner.' . $extension;
            if (in_array($extension, $allowedExtensions)) {
                $result = 1;
                if (!file_exists($uploadDirectory . DIRECTORY_SEPARATOR . 'home-banner') && !is_dir($uploadDirectory . DIRECTORY_SEPARATOR . 'home-banner')) {
                    mkdir($uploadDirectory . DIRECTORY_SEPARATOR . 'home-banner');
                }
                if (move_uploaded_file($_FILES['home_banner']['tmp_name'], $uploadDirectory . DIRECTORY_SEPARATOR . 'home-banner' . DIRECTORY_SEPARATOR . $imageName)) {
                    //$resizeObj = new Pt_Commons_ImageResize($uploadDirectory . DIRECTORY_SEPARATOR."home-banner". DIRECTORY_SEPARATOR . $imageName);
                    //$resizeObj->resizeImage(1301, 531, 'auto');
                    //$resizeObj->saveImage($uploadDirectory . DIRECTORY_SEPARATOR."home-banner". DIRECTORY_SEPARATOR . $imageName, 100);
                    $this->update(['image' => $imageName], 'banner_id = 1');
                }
            }
        }

        return $result;
    }

    public function fetchHomeBannerDetails()
    {
        return $this->fetchRow($this->select()->where('banner_id = ? ', 1));
    }

    public function fetchHomeBanner()
    {
        return $this->fetchRow($this->select()->where('banner_id = ? ', 1));
    }
}
