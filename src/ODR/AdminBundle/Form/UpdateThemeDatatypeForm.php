<?php

/**
 * Open Data Repository Data Publisher
 * UpdateThemeDatatype Form
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * Builds the Form used for modifying ThemeDatatype properties via
 * the right slideout in DisplayTemplate.
 *
 */

namespace ODR\AdminBundle\Form;

// Entities
use ODR\AdminBundle\Entity\ThemeDataType;
// ODR
use ODR\AdminBundle\Form\Type\DatatypeType;
use ODR\AdminBundle\Form\Type\ThemeElementType;
// Symfony Forms
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
// Symfony Form classes
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;

class UpdateThemeDatatypeForm extends AbstractType
{

    /**
     * {@inheritdoc}
     */
    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        $is_top_level = $options['is_top_level'];
        $multiple_allowed = $options['multiple_allowed'];

        $display_choices = [
            'Accordion' => ThemeDataType::ACCORDION_HEADER,
            'Tabbed' => ThemeDataType::TABBED_HEADER,
            'Select Box' => ThemeDataType::DROPDOWN_HEADER,
            'List' => ThemeDataType::LIST_HEADER,
            'Hide Header' => ThemeDataType::NO_HEADER,
            'Table' => ThemeDataType::DATATABLES_CONTENT,
            'Table (no header)' => ThemeDataType::DATATABLES_NO_HEADER_CONTENT,
        ];

        $builder->add(
            'dataType',
            DatatypeType::class
        );

        $builder->add(
            'themeElement',
            ThemeElementType::class
        );

        $builder->add(
            'display_type',
            ChoiceType::class,
            [
                'choices' => $display_choices,
                'label'  => 'Display As',
                'expanded' => false,
                'multiple' => false,
                'placeholder' => false
            ]
        );

        if ( !$is_top_level ) {
            $builder->add(
                'collapsed',
                CheckboxType::class,
                [
                    'required' => true,
                    'label' => 'Starts collapsed?'
                ]
            );
        }
    }


    /**
     * Returns the name of this type.
     *
     * @return string The name of this type
     */
    public function getName() {
        return 'UpdateThemeDatatypeForm';
    }


    /**
     * Returns the prefix of the template block name for this type.
     *
     * The block prefixes default to the underscored short class name with
     * the "Type" suffix removed (e.g. "UserProfileType" => "user_profile").
     *
     * @return string The prefix of the template block name
     */
    #[\Override]
    public function getBlockPrefix()
    {
        return 'UpdateThemeDatatypeForm';
    }


    /**
     * {@inheritdoc}
     */
    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults(
            [
                'data_class' => \ODR\AdminBundle\Entity\ThemeDatatype::class,
            ]
        );

        // Required options shouldn't have their defaults set
        $resolver->setRequired('multiple_allowed');
        $resolver->setRequired('is_top_level');
    }
}
