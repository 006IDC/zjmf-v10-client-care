<?php
namespace addon\six_client_care\service;

class Content
{
    private static $vars=['system_website_name','system_website_url','client_username','client_company','client_id','matched_product_count','product_name','product_id','host_id','product_due_time'];
    public static function variables(string $content): array
    {
        preg_match_all('/@var\(([A-Za-z_][A-Za-z0-9_]*)\)/',$content,$matches);
        return array_values(array_unique($matches[1]));
    }
    public static function render(string $template,array $vars,bool $html=true): string
    {
        foreach(self::variables($template) as $key) if(!in_array($key,self::$vars,true)||!array_key_exists($key,$vars)||!is_scalar($vars[$key]))throw new \InvalidArgumentException('未知或缺失的模板变量：'.$key);
        $result=preg_replace_callback('/@var\(([A-Za-z_][A-Za-z0-9_]*)\)/',function($match)use($vars,$html){$value=(string)$vars[$match[1]];return $html?htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'):$value;},$template);
        return $html?self::sanitize($result):$result;
    }
    public static function sanitize(string $html): string
    {
        if(!class_exists('DOMDocument'))throw new \RuntimeException('安全富文本处理需要 DOM 扩展');
        $document=new \DOMDocument('1.0','UTF-8');
        $prior=libxml_use_internal_errors(true);
        try {$document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>'.$html.'</body></html>',LIBXML_NONET);}
        finally {libxml_clear_errors();libxml_use_internal_errors($prior);}
        $body=$document->getElementsByTagName('body')->item(0);if(!$body)return '';
        self::walk($body);$output='';foreach($body->childNodes as $child)$output.=$document->saveHTML($child);
        return $output;
    }
    private static function walk(\DOMNode $parent): void
    {
        for($node=$parent->firstChild;$node;){
            $next=$node->nextSibling;
            if($node->nodeType===XML_COMMENT_NODE||$node->nodeType===XML_PI_NODE){$parent->removeChild($node);$node=$next;continue;}
            if($node->nodeType===XML_ELEMENT_NODE){
                $tag=strtolower($node->nodeName);
                if(in_array($tag,['script','style','svg','math','iframe','object','embed','template','noscript','form','input','button','textarea','select','link','meta','base'],true)){$parent->removeChild($node);$node=$next;continue;}
                self::walk($node);
                if(!in_array($tag,['div','p','br','ul','ol','li','strong','b','em','i','u','s','a','blockquote','h3','h4'],true)){
                    while($node->firstChild)$parent->insertBefore($node->firstChild,$node);
                    $parent->removeChild($node);$node=$next;continue;
                }
                for($i=$node->attributes->length-1;$i>=0;$i--){$attr=$node->attributes->item($i);$url=trim($attr->value);
                    if($tag==='a'&&$attr->name==='href'&&!preg_match('/[\x00-\x20\x7f]/',$url)&&preg_match('/^(https?:\/\/|mailto:)/i',$url)){$node->setAttribute('href',$url);continue;}
                    $node->removeAttribute($attr->name);
                }
                if($tag==='a'&&$node->hasAttribute('href'))$node->setAttribute('rel','noopener noreferrer');
            }
            $node=$next;
        }
    }
    public static function validate(string $title,string $body,string $channel,string $granularity): void
    {
        if(trim($title)===''||mb_strlen($title)>120||preg_match('/[\r\n\x00]/',$title))throw new \InvalidArgumentException('标题须为1至120字且不含换行');
        if(!in_array($channel,['inbox','email'],true)||!in_array($granularity,['client','host'],true))throw new \InvalidArgumentException('渠道或发送粒度无效');
        if(trim($body)===''||strlen($body)>65536)throw new \InvalidArgumentException('内容为空或超出长度限制');
        $combined=$title.' '.$body;
        if(strpos(preg_replace('/@var\(([A-Za-z_][A-Za-z0-9_]*)\)/','',$combined),'@var(')!==false)throw new \InvalidArgumentException('模板变量格式错误，请使用 @var(变量名)');
        foreach(self::variables($combined) as $key)if(!in_array($key,self::$vars,true)||($granularity==='client'&&in_array($key,['product_name','product_id','host_id','product_due_time'],true)))throw new \InvalidArgumentException('当前发送粒度不支持此变量：'.$key);
        if(trim(html_entity_decode(strip_tags(self::sanitize($body)),ENT_QUOTES|ENT_HTML5,'UTF-8'))==='')throw new \InvalidArgumentException('清洗后的通知内容为空');
    }
}
