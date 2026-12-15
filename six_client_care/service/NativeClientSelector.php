<?php
namespace addon\six_client_care\service;

use app\common\model\ClientModel;

/** Native list search, with care eligibility applied before its 50-row limit. */
final class NativeClientSelector extends ClientModel
{
    private $enabledOnly = true;
    private $selectedIds = null;

    // Match the runtime's native Model::db signature.
    public function db($scope = []): \think\db\BaseQuery
    {
        $query=parent::db($scope);
        if ($this->enabledOnly) { $query->where('c.status',1); }
        if ($this->selectedIds !== null) { $query->whereIn('c.id',$this->selectedIds ?: [0]); }
        return $query;
    }

    public static function listing(string $term, array $ids): array
    {
        $model=new self();
        // searchClient is fixed to 20 rows. The native list supports the
        // editor's existing 50 choices without duplicating search SQL.
        $result=$model->clientList(['keywords'=>mb_substr($term,0,100),
            'page'=>1,'limit'=>50,'orderby'=>'id','sort'=>'asc']);
        $list=$result['list'];
        if ($ids) {
            // Selected labels may include disabled customers as before. The
            // same native permission Hook still applies; no pagination filter.
            $selected=new self();
            $selected->enabledOnly=false;
            $selected->selectedIds=$ids;
            $result=$selected->searchClient(['keywords'=>''],'global');
            $list=array_merge($list,$result['list']);
        }
        $unique=[];
        foreach($list as $row) {
            $unique[(int)$row['id']]=['id'=>(int)$row['id'],'username'=>(string)$row['username']];
        }
        return ['list'=>array_values($unique)];
    }
}
