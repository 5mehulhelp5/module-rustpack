<?php
namespace Vendor\Page\Block\Config;

class Button extends \Magento\Framework\View\Element\Template
{
    protected function _prepareLayout()
    {
        $this->setTemplate('Vendor_Page::config/button.phtml');
        return parent::_prepareLayout();
    }
}
