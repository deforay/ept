<?php

class Application_Model_DbTable_HomeBanner extends Zend_Db_Table_Abstract
{
    protected $_name = 'home_banner';
    protected $_primary = 'banner_id';

    public function updateHomeBannerDetails($params)
    {
        $file = Pt_Commons_Upload::fromFiles('home_banner');
        // Check the new image before touching the current one, so a refused
        // upload leaves the banner as it was.
        if ($file === null || Pt_Commons_Upload::check($file, Pt_Commons_Upload::IMAGES) !== null) {
            return 0;
        }
        $bannerFolder = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'home-banner';
        // The posted value is only a flag; the file name comes from the database.
        if (isset($params['existImage']) && trim($params['existImage']) != '') {
            $storedName = basename((string) $this->getAdapter()->fetchOne(
                $this->select()->from($this->_name, ['image'])->where('banner_id = ?', 1)
            ));
            if ($storedName !== '' && $storedName !== '.' && $storedName !== '..' && is_file($bannerFolder . DIRECTORY_SEPARATOR . $storedName)) {
                unlink($bannerFolder . DIRECTORY_SEPARATOR . $storedName);
                $this->update(['image' => ''], 'banner_id = 1');
            }
        }
        $imageName = Pt_Commons_Upload::store($file, $bannerFolder, Pt_Commons_Upload::IMAGES, 'home_banner');
        if ($imageName !== null) {
            $this->update(['image' => $imageName], 'banner_id = 1');
        }
        return 1;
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
